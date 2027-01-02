<?php

namespace Escalated\Laravel\Services\Newsletter;

use Escalated\Laravel\Mail\NewsletterMail;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class NewsletterDispatcherService
{
    /** Retry backoff per attempt number (minutes): 1m, 5m, 30m. */
    private const BACKOFF_MINUTES = [1, 5, 30];

    public function __construct(private readonly BounceSuppressionStore $bounces) {}

    public function dispatchBatch(): void
    {
        if (! config('escalated.enable_newsletters', false)) {
            return;
        }

        $this->reclaimStuckRows();

        $batchSize = (int) config('escalated.newsletters.batch_size', 50);

        // Enforce the per-minute send rate across however many ticks run in a
        // minute (a cache counter keyed by the current minute), independent of
        // batch size / cron frequency.
        $rateLimit = (int) config('escalated.newsletters.rate_limit_per_minute', 60);
        $minute = fn () => app(TenantContext::class)->cacheKey('escalated:newsletters:sent:'.now()->format('YmdHi'));
        $allowance = RateLimiter::remaining($minute(), $rateLimit);

        if ($allowance > 0) {
            $ids = $this->dueDeliveries()->orderBy('id')->limit(min($batchSize, $allowance))->pluck('id');
            $optedOut = $this->optedOutAddresses($ids);

            foreach ($ids as $id) {
                // Taken one at a time, right before its mail: another run may
                // have sent it, or the newsletter may have been paused, since
                // the list was read.
                $claimed = $this->dueDeliveries()->whereKey($id)->update(['status' => 'queued', 'claimed_at' => now()]);
                // From the write connection: an older copy has no claim to clear.
                if ($claimed === 0 || ! $delivery = NewsletterDelivery::query()->useWritePdo()->find($id)) {
                    continue;
                }
                // Deliveries are planned for the whole list at once, and the
                // last may go out much later.
                if (isset($optedOut[Str::lower($delivery->email_at_send)]) || $this->mustNotMail($delivery)) {
                    $delivery->update(['status' => 'suppressed', 'claimed_at' => null, 'next_attempt_at' => null]);

                    continue;
                }
                // Overlapping runs share the rate of the current minute.
                if (RateLimiter::increment($minute(), 120) > $rateLimit) {
                    $delivery->update(['status' => 'pending', 'claimed_at' => null]);

                    break;
                }

                $this->dispatchOne($delivery);
            }
        }

        $this->finalizeCompletedNewsletters();
        $this->checkAutoPauseAcrossActiveNewsletters();
    }

    /** Deliveries to mail now. A paused newsletter keeps its remaining ones. */
    private function dueDeliveries(): Builder
    {
        return NewsletterDelivery::query()
            ->where('status', 'pending')
            ->whereIn('newsletter_id', Newsletter::query()->where('status', 'sending')->select('id'))
            ->where(function ($q) {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            });
    }

    /**
     * The addresses of these deliveries that opted out, in lower case, as keys.
     * Older contacts may share an address in other letter cases, and only one of
     * them may have opted out. No index helps here, so this runs once per batch.
     *
     * @param  Collection<int, mixed>  $ids
     * @return array<string, int>
     */
    private function optedOutAddresses(Collection $ids): array
    {
        $emails = NewsletterDelivery::query()->whereKey($ids->all())->pluck('email_at_send')
            ->map(fn (string $email) => Str::lower($email))->unique()->values();
        if ($emails->isEmpty()) {
            return [];
        }

        return Contact::query()->useWritePdo()
            ->whereNotNull('marketing_opt_out_at')
            ->whereRaw('LOWER(email) IN ('.$emails->map(fn () => '?')->implode(', ').')', $emails->all())
            ->pluck('email')
            ->map(fn (string $email) => Str::lower($email))->flip()->all();
    }

    /** Whether the contact has opted out, or the address bounced or complained, since planning. */
    private function mustNotMail(NewsletterDelivery $delivery): bool
    {
        // From the write connection, so an opt-out of a moment ago is seen.
        return Contact::query()->useWritePdo()->whereKey($delivery->contact_id)->whereNotNull('marketing_opt_out_at')->exists()
            || $this->bounces->isBounced($delivery->email_at_send);
    }

    private function dispatchOne(NewsletterDelivery $delivery): void
    {
        try {
            Mail::send(new NewsletterMail($delivery));
        } catch (Throwable $e) {
            Log::warning('Newsletter delivery failed', [
                'delivery_id' => $delivery->id,
                'error' => $e->getMessage(),
            ]);
            $next = $delivery->attempt_count + 1;
            $max = count(self::BACKOFF_MINUTES);
            if ($next >= $max) {
                $delivery->update([
                    'status' => 'failed',
                    'failure_reason' => $e->getMessage(),
                    'attempt_count' => $next,
                    'claimed_at' => null,
                    'next_attempt_at' => null,
                ]);
            } else {
                // Requeue with exponential backoff (1m, 5m, 30m) so the next
                // tick doesn't immediately retry a transient failure.
                $delivery->update([
                    'status' => 'pending',
                    'attempt_count' => $next,
                    'claimed_at' => null,
                    'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES[$next - 1]),
                ]);
            }

            return;
        }

        // Outside the try: a mail that went out is not sent again because
        // saving failed.
        $delivery->update([
            'status' => 'sent',
            'sent_at' => now(),
            'claimed_at' => null,
            'next_attempt_at' => null,
        ]);
        Newsletter::where('id', $delivery->newsletter_id)->increment('summary_sent');
    }

    private function reclaimStuckRows(): void
    {
        $cutoff = now()->subMinutes((int) config('escalated.newsletters.claim_timeout_minutes', 10));
        NewsletterDelivery::where('status', 'queued')
            ->where('claimed_at', '<', $cutoff)
            ->update(['status' => 'pending', 'claimed_at' => null]);
    }

    private function finalizeCompletedNewsletters(): void
    {
        Newsletter::where('status', 'sending')->get()->each(function (Newsletter $n) {
            $remaining = NewsletterDelivery::where('newsletter_id', $n->id)
                ->whereIn('status', ['pending', 'queued'])
                ->exists();
            if (! $remaining) {
                $n->update(['status' => 'sent', 'sent_at' => $n->sent_at ?? now()]);
            }
        });
    }

    private function checkAutoPauseAcrossActiveNewsletters(): void
    {
        $threshold = (int) config('escalated.newsletters.auto_pause_threshold', 100);
        $rate = (float) config('escalated.newsletters.auto_pause_bounce_rate', 0.05);

        Newsletter::where('status', 'sending')->get()->each(function (Newsletter $n) use ($threshold, $rate) {
            // Evaluate the hard-bounce rate over the FIRST `threshold` terminal
            // deliveries only (spec: ">5% in the first 100"), not cumulatively —
            // so the gate is an early circuit-breaker, not a running average.
            $firstTerminal = NewsletterDelivery::where('newsletter_id', $n->id)
                ->whereIn('status', ['sent', 'bounced', 'complained', 'failed'])
                ->orderBy('id')
                ->limit($threshold)
                ->pluck('status');

            if ($firstTerminal->count() < $threshold) {
                return;
            }

            $bounced = $firstTerminal->filter(fn ($status) => $status === 'bounced')->count();
            if (($bounced / $threshold) >= $rate) {
                $n->update(['status' => 'paused']);
                Log::warning('Newsletter auto-paused due to high bounce rate', [
                    'newsletter_id' => $n->id, 'bounced' => $bounced, 'sampled' => $threshold,
                ]);
            }
        });
    }
}

<?php

use Escalated\Laravel\Mail\NewsletterMail;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Services\Newsletter\BounceSuppressionStore;
use Escalated\Laravel\Services\Newsletter\NewsletterDispatcherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Mail::fake();
    config(['escalated.enable_newsletters' => true]);
    $this->dispatcher = app(NewsletterDispatcherService::class);
});

function makePendingDelivery(): NewsletterDelivery
{
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $contact = Contact::create(['email' => 'a-'.uniqid().'@example.com']);
    $n = Newsletter::create([
        'subject' => 'Hi', 'from_email' => 'f@x.com', 'target_list_id' => $list->id,
        'body_markdown' => 'hello', 'status' => 'sending', 'summary_total' => 1,
    ]);

    return NewsletterDelivery::create([
        'newsletter_id' => $n->id, 'contact_id' => $contact->id, 'email_at_send' => $contact->email,
        'status' => 'pending', 'tracking_token' => 'tok_'.uniqid(),
    ]);
}

it('claims pending rows, sends mail, and marks them sent', function () {
    $delivery = makePendingDelivery();
    $this->dispatcher->dispatchBatch();
    Mail::assertSent(NewsletterMail::class, 1);
    expect($delivery->fresh()->status)->toBe('sent');
    expect($delivery->fresh()->sent_at)->not->toBeNull();
});

it('does not mail a contact who opted out or whose address bounced after planning', function () {
    $optedOut = makePendingDelivery();
    $optedOut->contact->update(['marketing_opt_out_at' => now()]);
    $bounced = makePendingDelivery();
    app(BounceSuppressionStore::class)->markBounced($bounced->email_at_send);
    $other = makePendingDelivery();

    $this->dispatcher->dispatchBatch();

    Mail::assertSent(NewsletterMail::class, 1);
    expect($optedOut->fresh())->status->toBe('suppressed')->claimed_at->toBeNull()
        ->and($bounced->fresh()->status)->toBe('suppressed')
        ->and($other->fresh()->status)->toBe('sent')
        ->and($optedOut->newsletter->fresh())->status->toBe('sent')->summary_sent->toBe(0);
});

it('does not queue a mail again that went out before an error', function () {
    $delivery = makePendingDelivery();
    NewsletterDelivery::updated(function (NewsletterDelivery $saved) {
        if ($saved->status === 'sent') {
            throw new RuntimeException('Saving failed.');
        }
    });

    expect(fn () => $this->dispatcher->dispatchBatch())->toThrow(RuntimeException::class);

    Mail::assertSent(NewsletterMail::class, 1);
    expect($delivery->fresh()->status)->toBe('sent');
});

it('gives a delivery back when another run used up the rate', function () {
    config(['escalated.newsletters.rate_limit_per_minute' => 1]);
    $delivery = makePendingDelivery();
    RateLimiter::shouldReceive('remaining')->andReturn(1);
    RateLimiter::shouldReceive('increment')->once()->andReturn(2);

    $this->dispatcher->dispatchBatch();

    Mail::assertNothingSent();
    expect($delivery->fresh())->status->toBe('pending')->claimed_at->toBeNull();
});

it('respects the batch size config', function () {
    config(['escalated.newsletters.batch_size' => 2]);
    for ($i = 0; $i < 5; $i++) {
        makePendingDelivery();
    }
    $this->dispatcher->dispatchBatch();
    Mail::assertSent(NewsletterMail::class, 2);
});

it('flips the parent newsletter to sent once all deliveries are terminal', function () {
    $delivery = makePendingDelivery();
    $this->dispatcher->dispatchBatch();
    expect($delivery->newsletter->fresh()->status)->toBe('sent');
});

it('stops in the middle of a run when the newsletter is paused', function () {
    $first = makePendingDelivery();
    $second = $first->replicate();
    $second->forceFill(['tracking_token' => 'second-delivery', 'email_at_send' => 'second@example.com'])->save();
    NewsletterDelivery::updated(function (NewsletterDelivery $delivery) {
        if ($delivery->status === 'sent') {
            $delivery->newsletter()->update(['status' => 'paused']);
        }
    });

    $this->dispatcher->dispatchBatch();

    expect($first->fresh()->status)->toBe('sent')
        ->and($second->fresh()->status)->toBe('pending');
});

it('leaves the deliveries of a paused newsletter alone', function () {
    $delivery = makePendingDelivery();
    $delivery->newsletter->update(['status' => 'paused']);
    $this->dispatcher->dispatchBatch();
    Mail::assertNothingSent();
    expect($delivery->fresh()->status)->toBe('pending');
});

it('does nothing when the feature flag is off', function () {
    config(['escalated.enable_newsletters' => false]);
    $delivery = makePendingDelivery();
    $this->dispatcher->dispatchBatch();
    Mail::assertNothingSent();
    expect($delivery->fresh()->status)->toBe('pending');
});

it('enforces the per-minute rate limit across ticks', function () {
    config(['escalated.newsletters.rate_limit_per_minute' => 2, 'escalated.newsletters.batch_size' => 50]);
    for ($i = 0; $i < 5; $i++) {
        makePendingDelivery();
    }

    // First tick sends up to the rate cap...
    $this->dispatcher->dispatchBatch();
    Mail::assertSent(NewsletterMail::class, 2);

    // ...and a second tick in the same minute sends no more (cap exhausted).
    $this->dispatcher->dispatchBatch();
    Mail::assertSent(NewsletterMail::class, 2);
    expect(NewsletterDelivery::where('status', 'pending')->count())->toBe(3);
});

it('does not claim a delivery whose backoff time is in the future', function () {
    $delivery = makePendingDelivery();
    $delivery->update(['next_attempt_at' => now()->addMinutes(5), 'attempt_count' => 1]);

    $this->dispatcher->dispatchBatch();

    Mail::assertNothingSent();
    expect($delivery->fresh()->status)->toBe('pending');
});

it('auto-pauses a campaign whose first-N deliveries exceed the bounce rate', function () {
    config(['escalated.newsletters.auto_pause_threshold' => 4, 'escalated.newsletters.auto_pause_bounce_rate' => 0.05]);

    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $newsletter = Newsletter::create([
        'subject' => 'Hi', 'from_email' => 'f@x.com', 'target_list_id' => $list->id,
        'body_markdown' => 'hello', 'status' => 'sending', 'summary_total' => 6,
    ]);

    $make = function (string $status) use ($newsletter) {
        $contact = Contact::create(['email' => uniqid().'@example.com']);

        return NewsletterDelivery::create([
            'newsletter_id' => $newsletter->id, 'contact_id' => $contact->id,
            'email_at_send' => $contact->email, 'status' => $status, 'tracking_token' => 'tok_'.uniqid(),
        ]);
    };

    // First 4 terminal deliveries: 1 hard bounce = 25% (> 5%).
    $make('sent');
    $make('bounced');
    $make('sent');
    $make('sent');
    // A pending tail so the campaign isn't finalized to "sent" before the check.
    $make('pending');
    $make('pending');

    config(['escalated.newsletters.rate_limit_per_minute' => 1]);
    $this->dispatcher->dispatchBatch();

    expect($newsletter->fresh()->status)->toBe('paused');
});

it('does not mail an address that opted out as another contact, in another letter case', function () {
    $planned = makePendingDelivery();
    Contact::create(['email' => strtoupper($planned->email_at_send), 'marketing_opt_out_at' => now()]);
    $other = makePendingDelivery();
    Contact::create(['email' => strtoupper($other->email_at_send)]);

    $this->dispatcher->dispatchBatch();

    expect($planned->fresh()->status)->toBe('suppressed')
        ->and($other->fresh()->status)->toBe('sent');
})->skip(fn () => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB keep such addresses unique');

it('looks for opted-out addresses once per batch, and for the contact before each mail', function () {
    $first = makePendingDelivery();
    $second = makePendingDelivery();
    $third = makePendingDelivery();
    NewsletterDelivery::updated(function (NewsletterDelivery $delivery) use ($first, $second) {
        if ($delivery->is($first) && $delivery->status === 'sent') {
            $second->contact->update(['marketing_opt_out_at' => now()]);
        }
    });
    $lookups = 0;
    DB::listen(function ($query) use (&$lookups) {
        $lookups += str_contains($query->sql, 'LOWER(email)') ? 1 : 0;
    });

    $this->dispatcher->dispatchBatch();

    expect($lookups)->toBe(1)
        ->and($first->fresh()->status)->toBe('sent')
        ->and($second->fresh()->status)->toBe('suppressed')
        ->and($third->fresh()->status)->toBe('sent');
});

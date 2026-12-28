<?php

namespace Escalated\Laravel\Console\Commands;

use Carbon\Carbon;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Attachment;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\GuestVerification;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SlackInboundEvent;
use Escalated\Laravel\Models\SlackThread;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AttachmentService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

class PurgeExpiredDataCommand extends Command
{
    protected $signature = 'escalated:purge-expired
                            {--dry-run : Show what would be purged without actually deleting}
                            {--force : Force permanent delete instead of soft-delete}';

    protected $description = 'Purge expired data based on configured retention policies';

    /**
     * Map retention setting values to days.
     */
    protected array $retentionDaysMap = [
        'never' => null,
        '90_days' => 90,
        '180_days' => 180,
        '365_days' => 365,
        '1_year' => 365,
        '2_years' => 730,
        '3_years' => 1095,
        '5_years' => 1825,
    ];

    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $isForce = $this->option('force');

        if ($isDryRun) {
            $this->info('DRY RUN — no data will be deleted.');
        }

        $this->purgeClosedTickets($isDryRun, $isForce);
        $this->purgeAttachments($isDryRun, $isForce);
        $this->purgeAuditLogs($isDryRun, $isForce);
        $this->permanentDeleteGraceExpired($isDryRun);
        $this->removeDetachedAttachments($isDryRun);
        $expiredProofs = GuestVerification::where('expires_at', '<=', now());
        $this->line('Expired guest verification records: '.$expiredProofs->count());
        if (! $isDryRun) {
            $expiredProofs->delete();
        }

        $this->info('Purge complete.');

        return self::SUCCESS;
    }

    protected function purgeClosedTickets(bool $dryRun, bool $force): void
    {
        $setting = EscalatedSettings::get('retention_closed_tickets', 'never');
        $days = $this->retentionDaysMap[$setting] ?? null;

        if ($days === null) {
            $this->line('Closed tickets: retention set to never, skipping.');

            return;
        }

        $cutoff = Carbon::now()->subDays($days);
        $table = Escalated::table('tickets');

        $query = Escalated::query($table)
            ->where('status', 'closed')
            ->where('closed_at', '<', $cutoff)
            ->whereNull('deleted_at');

        $count = $query->count();
        $this->line("Closed tickets: {$count} records older than {$days} days.");

        if (! $dryRun && $count > 0) {
            if ($force) {
                $removed = $this->removeTickets($query);
                $this->info("Permanently deleted {$removed} closed tickets.");
            } else {
                Escalated::query($table)
                    ->where('status', 'closed')
                    ->where('closed_at', '<', $cutoff)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => now()]);
                $this->info("Soft-deleted {$count} closed tickets (30-day grace period).");
            }
        }
    }

    protected function purgeAttachments(bool $dryRun, bool $force): void
    {
        $setting = EscalatedSettings::get('retention_attachments', 'never');
        $days = $this->retentionDaysMap[$setting] ?? null;

        if ($days === null) {
            $this->line('Attachments: retention set to never, skipping.');

            return;
        }

        $cutoff = Carbon::now()->subDays($days);
        $table = Escalated::table('attachments');

        if (! Escalated::schema()->hasTable($table)) {
            $this->line('Attachments table not found, skipping.');

            return;
        }

        $count = Escalated::query($table)
            ->where('created_at', '<', $cutoff)
            ->count();

        $this->line("Attachments: {$count} records older than {$days} days.");

        if (! $dryRun && $count > 0) {
            $removed = $this->removeAttachments(Attachment::query()->where('created_at', '<', $cutoff));
            $this->info("Deleted {$removed} attachments.");
        }
    }

    protected function purgeAuditLogs(bool $dryRun, bool $force): void
    {
        $setting = EscalatedSettings::get('retention_audit_logs', 'never');
        $days = $this->retentionDaysMap[$setting] ?? null;

        if ($days === null) {
            $this->line('Audit logs: retention set to never, skipping.');

            return;
        }

        $cutoff = Carbon::now()->subDays($days);
        $table = Escalated::table('audit_logs');

        if (! Escalated::schema()->hasTable($table)) {
            $this->line('Audit logs table not found, skipping.');

            return;
        }

        $count = Escalated::query($table)
            ->where('created_at', '<', $cutoff)
            ->count();

        $this->line("Audit logs: {$count} records older than {$days} days.");

        if (! $dryRun && $count > 0) {
            Escalated::query($table)
                ->where('created_at', '<', $cutoff)
                ->delete();
            $this->info("Deleted {$count} audit log entries.");
        }
    }

    /**
     * Permanently delete soft-deleted records that have exceeded the 30-day grace period.
     */
    protected function permanentDeleteGraceExpired(bool $dryRun): void
    {
        $gracePeriod = Carbon::now()->subDays(30);
        $table = Escalated::table('tickets');

        $query = Escalated::query($table)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<', $gracePeriod);
        $count = $query->count();

        if ($count === 0) {
            $this->line('No soft-deleted records past grace period.');

            return;
        }

        $this->line("Grace period expired: {$count} soft-deleted tickets for permanent removal.");

        if (! $dryRun) {
            $removed = $this->removeTickets($query);
            $this->info("Permanently removed {$removed} tickets past 30-day grace period.");
        }
    }

    /**
     * Permanently delete the tickets a query selects, with everything that
     * holds their correspondence: attachments, the logged inbound emails and
     * the text of Slack messages. Their files go afterwards, in
     * removeDetachedAttachments().
     */
    protected function removeTickets(Builder $query): int
    {
        $removed = 0;
        $eligible = clone $query;

        $query->select('id')->chunkById(100, function ($rows) use ($eligible, &$removed) {
            foreach ($rows as $row) {
                $removed += (int) Escalated::db()->transaction(fn () => $this->removeTicket($eligible, $row->id), 3);
            }
        });

        return $removed;
    }

    private function removeTicket(Builder $eligible, int|string $id): bool
    {
        // The ticket may have been reopened or restored since it was selected.
        if ((clone $eligible)->where('id', $id)->lockForUpdate()->first(['id']) === null) {
            return false;
        }

        $ticket = Ticket::withoutGlobalScopes()->findOrFail($id);
        $replyIds = Reply::withoutGlobalScopes()->where('ticket_id', $ticket->id)->select('id');

        // Files cannot be rolled back, so here the attachments only lose their
        // owner. The records stay until the files are deleted.
        $attachmentIds = Attachment::query()->where(fn ($query) => $query
            ->where(fn ($query) => $query->where('attachable_type', $ticket->getMorphClass())->where('attachable_id', $ticket->id))
            ->orWhere(fn ($query) => $query->where('attachable_type', (new Reply)->getMorphClass())->whereIn('attachable_id', $replyIds)))
            ->pluck('id');
        foreach ($attachmentIds->chunk(500) as $ids) {
            // Not a tenant-checked write: 0 is deliberately no existing owner.
            Escalated::db()->table(Escalated::table('attachments'))->whereIn('id', $ids)->update(['attachable_id' => Attachment::DETACHED]);
        }

        $this->clearInboundEmails($ticket, $replyIds);
        $this->clearSlackMessages($ticket);
        $ticket->forceDelete();

        return true;
    }

    /**
     * Delete the attachments of removed tickets with their files, including
     * those whose file could not be deleted on an earlier run.
     */
    protected function removeDetachedAttachments(bool $dryRun): void
    {
        if (! Escalated::schema()->hasTable(Escalated::table('attachments'))) {
            return;
        }

        $detached = Attachment::query()->where('attachable_id', Attachment::DETACHED);
        $this->line('Attachments of removed tickets: '.$detached->count());

        if (! $dryRun) {
            $this->removeAttachments($detached);
        }
    }

    /** Delete attachments with their files. Returns how many were deleted. */
    protected function removeAttachments(EloquentBuilder $query): int
    {
        $service = app(AttachmentService::class);
        $removed = 0;

        $query->chunkById(100, function ($attachments) use ($service, &$removed) {
            foreach ($attachments as $attachment) {
                try {
                    $service->delete($attachment) ? $removed++ : $this->warn("Attachment {$attachment->id}: the file could not be deleted.");
                } catch (\Throwable $e) {
                    $this->warn("Attachment {$attachment->id}: {$e->getMessage()}");
                }
            }
        });

        return $removed;
    }

    /**
     * Empty the logged emails of a ticket. The Message-IDs stay as receipts:
     * without them a redelivered email would open a new ticket.
     */
    private function clearInboundEmails(Ticket $ticket, EloquentBuilder $replyIds): void
    {
        $emails = fn () => InboundEmail::query()->where(fn ($query) => $query
            ->where('ticket_id', $ticket->id)->orWhereIn('reply_id', $replyIds));

        $emails()->whereNull('message_id')->delete();
        $emails()->update([
            'from_email' => '', 'from_name' => null, 'to_email' => '', 'subject' => '',
            'body_text' => null, 'body_html' => null, 'raw_headers' => null, 'error_message' => null,
            'ticket_id' => null, 'reply_id' => null,
            // A failed or pending record without a ticket would be processed again.
            'status' => 'processed',
        ]);
    }

    /**
     * Empty the stored Slack messages of a ticket. The rows stay as receipts:
     * without them Slack could deliver the conversation again as new.
     */
    protected function clearSlackMessages(Ticket $ticket): void
    {
        $threads = SlackThread::query()->where('ticket_id', $ticket->id)->select('thread_key');

        // Written without loading the models: saving one decrypts its old
        // payload, which fails once the key it was encrypted with is gone.
        // One statement, so no event is marked failed with its text still
        // there. MySQL assigns in order, so last_error reads the old status.
        SlackInboundEvent::query()
            ->where(fn ($query) => $query->where('ticket_id', $ticket->id)->orWhereIn('thread_key', $threads))
            ->update([
                'payload' => (new SlackInboundEvent(['payload' => []]))->getAttributes()['payload'],
                'last_error' => Escalated::db()->raw("CASE WHEN status = 'pending' THEN 'ticket_missing' ELSE last_error END"),
                'status' => Escalated::db()->raw("CASE WHEN status = 'pending' THEN 'failed' ELSE status END"),
            ]);
    }
}

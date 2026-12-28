<?php

namespace Escalated\Laravel\Console\Commands;

use Escalated\Laravel\Exceptions\MailboxBusyException;
use Escalated\Laravel\Exceptions\MailboxLostException;
use Escalated\Laravel\Mail\Adapters\ImapAdapter;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PollImapCommand extends Command
{
    protected $signature = 'escalated:poll-imap
        {--limit=50 : Maximum number of emails to process per run}
        {--dry-run : Parse and display emails without processing them}';

    protected $description = 'Poll the configured IMAP mailbox for new inbound emails';

    public function handle(InboundEmailService $service, ImapAdapter $imap): int
    {
        if (! EscalatedSettings::getBool('inbound_email_enabled', (bool) config('escalated.inbound_email.enabled', false))) {
            $this->error('Inbound email is disabled. Enable it in admin settings or set ESCALATED_INBOUND_EMAIL=true in .env.');

            return self::FAILURE;
        }

        $adapter = EscalatedSettings::get('inbound_email_adapter', config('escalated.inbound_email.adapter', 'mailgun'));
        if ($adapter !== 'imap') {
            $this->warn("Inbound email adapter is not set to IMAP. Current adapter: {$adapter}");
        }

        $host = EscalatedSettings::get('imap_host', config('escalated.inbound_email.imap.host'));
        if (empty($host)) {
            $this->error('IMAP host is not configured. Set ESCALATED_IMAP_HOST in .env.');

            return self::FAILURE;
        }

        if (! $imap->available()) {
            $this->error('The IMAP PHP extension is not installed. Install php-imap to use this command.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('--limit must be a whole number of 1 or more.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');

        $this->info("Connecting to IMAP server: {$host}...");

        $processed = 0;
        $failed = 0;

        try {
            $count = $imap->poll(function (?InboundMessage $message, ?\Throwable $error, ?string $mailboxId) use ($service, $dryRun, &$processed, &$failed) {
                if ($dryRun) {
                    $this->line($message
                        ? "  [DRY RUN] From: {$message->fromEmail} | Subject: ".Str::limit($message->subject, 50)
                        : "  [DRY RUN] Unreadable message ({$mailboxId}): {$error?->getMessage()}");
                    $message ? $processed++ : $failed++;

                    return false;
                }

                $record = $this->processMessage($service, $message, $error, $mailboxId);
                $record && ($record->isProcessed() || $record->isIgnored()) ? $processed++ : $failed++;

                // Read once there is a record of the outcome, a failed one
                // included. One still pending is offered again later.
                return $record !== null && (! $record->isPending() || $record->ticket_id !== null);
            }, $limit);
        } catch (MailboxBusyException) {
            $this->info('The mailbox is still being polled by another run. Nothing to do.');

            return self::SUCCESS;
        } catch (MailboxLostException $e) {
            $this->warn($e->getMessage());
            if ($cause = $e->getPrevious()) {
                report($cause);
                $this->warn("Cause: {$cause->getMessage()}");
            }
            $this->warn("Stopped early: {$processed} processed, {$failed} failed. The other messages stay unread for the next run.");

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error("Failed to fetch IMAP messages: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Found {$count} unread message(s).");

        if ($count === 0) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info("Complete: {$processed} processed, {$failed} failed.");

        if ($count > $limit) {
            $remaining = $count - $limit;
            $this->warn("{$remaining} message(s) left unread due to --limit={$limit}. Run again to process more.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Process one message and return its record, or null when nothing could
     * be recorded (the database is unavailable, say).
     */
    private function processMessage(InboundEmailService $service, ?InboundMessage $message, ?\Throwable $error, ?string $mailboxId): ?InboundEmail
    {
        try {
            if ($message === null) {
                throw $error ?? new \RuntimeException('Unreadable message.');
            }
            $record = $service->process($message, 'imap');
            $this->line("  [{$record->status}] From: {$message->fromEmail} | Subject: ".Str::limit($message->subject, 50)." | Ticket: {$record->ticket_id}");

            return $record;
        } catch (\Throwable $e) {
            Log::error('Escalated: Failed to process IMAP message.', ['message' => $mailboxId, 'error' => $e->getMessage()]);
            $this->error("  [ERROR] {$mailboxId} | From: {$message?->fromEmail} | {$e->getMessage()}");

            return rescue(fn () => $service->recordUnreadable('imap', $e, $message, $mailboxId));
        }
    }
}

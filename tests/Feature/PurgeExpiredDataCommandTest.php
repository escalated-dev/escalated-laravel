<?php

use Escalated\Laravel\Models\Attachment;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SlackInboundEvent;
use Escalated\Laravel\Models\SlackThread;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AttachmentService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['escalated.storage.disk' => 'local']);

    $this->ticketWithMail = function (array $attributes) {
        $ticket = Ticket::factory()->create($attributes);
        $reply = Reply::create(['ticket_id' => $ticket->id, 'body' => 'r', 'is_internal_note' => false]);
        $service = app(AttachmentService::class);
        $service->storeContent($ticket, 'a', 'a.txt', 'text/plain');
        $service->storeContent($reply, 'b', 'b.txt', 'text/plain');
        foreach ([['ticket_id' => $ticket->id], ['reply_id' => $reply->id]] as $i => $link) {
            InboundEmail::create($link + ['message_id' => "<{$ticket->id}.{$i}@example.net>", 'from_email' => 'c@example.net', 'to_email' => 's@example.com', 'subject' => 's', 'body_text' => 'private', 'adapter' => 'imap', 'status' => 'processed']);
        }

        return $ticket;
    };
    $this->files = fn () => count(Storage::disk('local')->allFiles());
});

it('removes files and logged mail with tickets past the grace period, and nothing of other tickets', function () {
    $gone = ($this->ticketWithMail)(['status' => 'closed']);
    $kept = ($this->ticketWithMail)(['status' => 'closed']);
    $inGrace = ($this->ticketWithMail)(['status' => 'closed']);
    Ticket::whereKey($gone->id)->update(['deleted_at' => now()->subDays(31)]);
    Ticket::whereKey($inGrace->id)->update(['deleted_at' => now()->subDays(29)]);

    $this->artisan('escalated:purge-expired', ['--dry-run' => true])->assertSuccessful();
    expect(($this->files)())->toBe(6);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Ticket::withTrashed()->pluck('id')->all())->toBe([$kept->id, $inGrace->id])
        ->and(($this->files)())->toBe(4)
        ->and(Attachment::count())->toBe(4)
        ->and(InboundEmail::count())->toBe(4);
});

it('keeps files through the grace period and removes them at once with --force', function () {
    EscalatedSettings::set('retention_closed_tickets', '90_days');
    ($this->ticketWithMail)(['status' => 'closed', 'closed_at' => now()->subDays(100)]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();
    expect(Ticket::count())->toBe(0)->and(($this->files)())->toBe(2)->and(InboundEmail::count())->toBe(2);

    Ticket::withTrashed()->restore();
    $this->artisan('escalated:purge-expired', ['--force' => true])->assertSuccessful();
    expect(Ticket::withTrashed()->count())->toBe(0)->and(($this->files)())->toBe(0)->and(InboundEmail::count())->toBe(0);
});

it('deletes the files of expired attachments', function () {
    EscalatedSettings::set('retention_attachments', '90_days');
    ($this->ticketWithMail)([]);
    Attachment::query()->orderBy('id')->first()->forceFill(['created_at' => now()->subDays(100)])->save();

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Attachment::count())->toBe(1)->and(($this->files)())->toBe(1);
});

it('keeps a ticket whose files could not be deleted', function () {
    $ticket = ($this->ticketWithMail)([]);
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);
    $broken = Mockery::mock(FilesystemAdapter::class);
    $broken->shouldReceive('delete')->andReturn(false);
    Storage::set('broken', $broken);
    Attachment::query()->update(['disk' => 'broken']);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Ticket::withTrashed()->count())->toBe(1)->and(Attachment::count())->toBe(2)->and(InboundEmail::count())->toBe(2);
});

it('empties the Slack messages of a removed ticket but keeps their receipts', function () {
    $ticket = Ticket::factory()->create();
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);
    $thread = ['app_key' => 'default', 'workspace_id' => 'T1', 'channel_id' => 'C1', 'thread_ts' => '1.1', 'thread_key' => str_repeat('a', 64)];
    SlackThread::create($thread + ['ticket_id' => $ticket->id]);
    foreach (['processed' => $ticket->id, 'pending' => null] as $status => $ticketId) {
        SlackInboundEvent::create($thread + ['ticket_id' => $ticketId, 'event_key' => hash('sha256', $status), 'message_key' => hash('sha256', 'm'.$status), 'event_id' => $status, 'payload_hash' => 'h', 'payload' => ['event' => ['text' => 'private']], 'status' => $status]);
    }

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(SlackThread::count())->toBe(1)
        ->and(SlackInboundEvent::orderBy('id')->get()->map(fn ($event) => [$event->status, $event->payload])->all())
        ->toBe([['processed', []], ['failed', []]]);
});

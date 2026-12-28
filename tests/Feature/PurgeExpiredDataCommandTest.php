<?php

use Escalated\Laravel\Contracts\TenantResolver;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Models\Attachment;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SlackInboundEvent;
use Escalated\Laravel\Models\SlackThread;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AttachmentService;
use Escalated\Laravel\Services\InboundEmailService;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tests\Fixtures\TestTenantResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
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
        ->and(InboundEmail::where('body_text', 'private')->count())->toBe(4)
        ->and(InboundEmail::count())->toBe(6);
});

it('keeps files through the grace period and removes them at once with --force', function () {
    EscalatedSettings::set('retention_closed_tickets', '90_days');
    ($this->ticketWithMail)(['status' => 'closed', 'closed_at' => now()->subDays(100)]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();
    expect(Ticket::count())->toBe(0)->and(($this->files)())->toBe(2)->and(InboundEmail::count())->toBe(2);

    Ticket::withTrashed()->restore();
    $this->artisan('escalated:purge-expired', ['--force' => true])->assertSuccessful();
    expect(Ticket::withTrashed()->count())->toBe(0)->and(($this->files)())->toBe(0)->and(InboundEmail::where('body_text', 'private')->count())->toBe(0);
});

it('deletes the files of expired attachments', function () {
    EscalatedSettings::set('retention_attachments', '90_days');
    ($this->ticketWithMail)([]);
    Attachment::query()->orderBy('id')->first()->forceFill(['created_at' => now()->subDays(100)])->save();

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Attachment::count())->toBe(1)->and(($this->files)())->toBe(1);
});

it('keeps the record of a file that could not be deleted and tries again', function () {
    $ticket = ($this->ticketWithMail)([]);
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);
    $broken = Mockery::mock(FilesystemAdapter::class);
    $broken->shouldReceive('delete')->andReturn(false);
    Storage::set('broken', $broken);
    Attachment::query()->update(['disk' => 'broken']);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Ticket::withTrashed()->count())->toBe(0)
        ->and(Attachment::count())->toBe(2)
        ->and(Attachment::first()->attachable)->toBeNull()
        ->and(($this->files)())->toBe(2);

    Attachment::query()->update(['disk' => 'local']);
    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Attachment::count())->toBe(0)->and(($this->files)())->toBe(0);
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

it('keeps a file another attachment still uses, and deletes it with the last one', function () {
    $gone = Ticket::factory()->create();
    $kept = Ticket::factory()->create();
    $file = app(AttachmentService::class)->storeContent($gone, 'shared', 'a.txt', 'text/plain');
    $other = $file->replicate()->forceFill(['attachable_id' => $kept->id]);
    $other->save();
    Ticket::whereKey($gone->id)->update(['deleted_at' => now()->subDays(31)]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Attachment::pluck('id')->all())->toBe([$other->id]);
    Storage::disk('local')->assertExists($file->path);

    // A ticket in its grace period still counts as a user of the file.
    Ticket::whereKey($kept->id)->update(['deleted_at' => now()->subDays(29)]);
    $this->artisan('escalated:purge-expired')->assertSuccessful();
    Storage::disk('local')->assertExists($file->path);

    Ticket::withTrashed()->whereKey($kept->id)->update(['deleted_at' => now()->subDays(31)]);
    $this->artisan('escalated:purge-expired')->assertSuccessful();
    expect(Attachment::count())->toBe(0);
    Storage::disk('local')->assertMissing($file->path);
});

it('deletes a file whose expired attachments all share it', function () {
    EscalatedSettings::set('retention_attachments', '90_days');
    $file = app(AttachmentService::class)->storeContent(Ticket::factory()->create(), 'shared', 'a.txt', 'text/plain');
    $file->replicate()->save();
    Attachment::query()->update(['created_at' => now()->subDays(100)]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Attachment::count())->toBe(0)->and(($this->files)())->toBe(0);
});

it('keeps a ticket that stopped being eligible while the purge was running', function (array $selected, array $changed, array $options) {
    EscalatedSettings::set('retention_closed_tickets', '90_days');
    $first = ($this->ticketWithMail)([]);
    $second = ($this->ticketWithMail)([]);
    Ticket::query()->update($selected);
    // Both tickets are in the selected batch before the first one is removed.
    Ticket::forceDeleted(function (Ticket $ticket) use ($first, $second, $changed) {
        if ($ticket->is($first)) {
            Ticket::withTrashed()->whereKey($second->id)->update($changed);
        }
    });

    $this->artisan('escalated:purge-expired', $options)->assertSuccessful();

    expect(Ticket::withTrashed()->pluck('id')->all())->toBe([$second->id])
        ->and(Reply::where('ticket_id', $second->id)->count())->toBe(1)
        ->and(Attachment::count())->toBe(2)
        ->and(($this->files)())->toBe(2)
        ->and(InboundEmail::where('body_text', 'private')->count())->toBe(2);
})->with([
    'reopened' => fn () => [['status' => 'closed', 'closed_at' => now()->subDays(100)], ['status' => 'reopened', 'closed_at' => null], ['--force' => true]],
    'closed again later' => fn () => [['status' => 'closed', 'closed_at' => now()->subDays(100)], ['closed_at' => now()], ['--force' => true]],
    'restored' => fn () => [['deleted_at' => now()->subDays(31)], ['deleted_at' => null], []],
]);

it('keeps the files when removing the ticket fails', function () {
    $ticket = ($this->ticketWithMail)([]);
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);
    Ticket::forceDeleted(fn () => throw new RuntimeException('stopped'));

    expect(fn () => $this->artisan('escalated:purge-expired')->run())->toThrow(RuntimeException::class, 'stopped');

    expect(Ticket::withTrashed()->count())->toBe(1)
        ->and(Attachment::where('attachable_id', '>', 0)->count())->toBe(2)
        ->and(($this->files)())->toBe(2)
        ->and(InboundEmail::where('body_text', 'private')->count())->toBe(2);
});

it('keeps only what recognises a redelivered email', function () {
    $ticket = ($this->ticketWithMail)([]);
    $email = InboundEmail::where('ticket_id', $ticket->id)->sole();
    $email->update(['from_name' => 'Maria', 'body_html' => '<p>private</p>', 'raw_headers' => 'From: c@example.net', 'status' => 'failed', 'error_message' => 'c@example.net']);
    InboundEmail::create(['ticket_id' => $ticket->id, 'message_id' => null, 'from_email' => 'c@example.net', 'to_email' => 's@example.com', 'subject' => 's', 'adapter' => 'imap', 'status' => 'processed']);
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(InboundEmail::count())->toBe(2)
        ->and($email->fresh()->only(['message_id', 'from_email', 'from_name', 'to_email', 'subject', 'body_text', 'body_html', 'raw_headers', 'error_message', 'ticket_id', 'reply_id', 'status']))->toBe([
            'message_id' => $email->message_id, 'from_email' => '', 'from_name' => null, 'to_email' => '', 'subject' => '', 'body_text' => null,
            'body_html' => null, 'raw_headers' => null, 'error_message' => null, 'ticket_id' => null, 'reply_id' => null, 'status' => 'processed',
        ]);

    $this->travel(1)->days();
    foreach (InboundEmail::pluck('message_id') as $messageId) {
        app(InboundEmailService::class)->process(new InboundMessage(
            fromEmail: 'c@example.net', fromName: null, toEmail: 's@example.com', subject: 's', bodyText: 'private', bodyHtml: null, messageId: $messageId,
        ), 'imap');
    }

    expect(Ticket::withTrashed()->count())->toBe(0)->and(InboundEmail::whereNotNull('body_text')->count())->toBe(0);
});

it('empties Slack messages that can no longer be decrypted', function () {
    $ticket = Ticket::factory()->create();
    Ticket::whereKey($ticket->id)->update(['deleted_at' => now()->subDays(31)]);
    $event = SlackInboundEvent::create(['app_key' => 'default', 'workspace_id' => 'T1', 'channel_id' => 'C1', 'thread_ts' => '1.1', 'thread_key' => str_repeat('a', 64),
        'ticket_id' => $ticket->id, 'event_key' => str_repeat('b', 64), 'message_key' => str_repeat('c', 64), 'event_id' => 'e', 'payload_hash' => 'h', 'payload' => [], 'status' => 'processed']);
    SlackInboundEvent::query()->toBase()->update(['payload' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('{"event":{"text":"private"}}')]);

    $this->artisan('escalated:purge-expired')->assertSuccessful();

    expect(Ticket::withTrashed()->count())->toBe(0)->and($event->fresh()->payload)->toBe([]);
});

it('purges one tenant and keeps the files another tenant uses', function () {
    $resolver = new TestTenantResolver;
    app()->instance(TenantResolver::class, $resolver);
    config(['escalated.tenancy.enabled' => true]);
    $context = app(TenantContext::class);
    $gone = $context->run('a', fn () => ($this->ticketWithMail)([]));
    $context->run('b', function () use ($gone) {
        $other = ($this->ticketWithMail)([]);
        Attachment::query()->update(['path' => Attachment::query()->toBase()->newQuery()->from('escalated_attachments')->where('attachable_id', $gone->id)->value('path')]);
        Ticket::whereKey($other->id)->update(['deleted_at' => now()->subDays(31)]);
    });
    $context->run('a', fn () => Ticket::whereKey($gone->id)->update(['deleted_at' => now()->subDays(31)]));
    $shared = $context->run('b', fn () => Attachment::first()->path);

    $context->run('a', fn () => $this->artisan('escalated:purge-expired')->assertSuccessful()->run());

    expect($context->run('a', fn () => [Ticket::withTrashed()->count(), Attachment::count(), InboundEmail::where('body_text', 'private')->count()]))->toBe([0, 0, 0])
        ->and($context->run('b', fn () => [Ticket::withTrashed()->count(), Attachment::count(), InboundEmail::where('body_text', 'private')->count()]))->toBe([1, 2, 2]);
    Storage::disk('local')->assertExists($shared);
});

it('tells apart files whose names differ only in letter case', function () {
    // The way MySQL compares text by default.
    $table = (new Attachment)->getTable();
    if (Escalated::db()->getDriverName() === 'sqlite') {
        Escalated::schema()->table($table, fn (Blueprint $blueprint) => $blueprint->string('path')->collation('nocase')->change());
    }
    $ticket = Ticket::factory()->create();
    $upper = app(AttachmentService::class)->storeContent($ticket, 'one', 'a.txt', 'text/plain');
    $lower = $upper->replicate()->forceFill(['path' => strtolower($upper->path)]);
    $lower->save();
    $upper->forceFill(['path' => strtoupper($lower->path)])->save();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->with($upper->path)->andReturn(true);
    Storage::set('case', $disk);
    Attachment::query()->update(['disk' => 'case']);

    expect(app(AttachmentService::class)->delete($upper->fresh()))->toBeTrue()
        ->and(Attachment::whereKey($lower->id)->exists())->toBeTrue();
});

it('reports files left by an earlier run on a dry run, without deleting them', function () {
    $ticket = ($this->ticketWithMail)([]);
    Attachment::query()->update(['attachable_id' => Attachment::DETACHED]);

    $this->artisan('escalated:purge-expired', ['--dry-run' => true])
        ->expectsOutputToContain('Attachments of removed tickets: 2')->assertSuccessful();

    expect(Attachment::count())->toBe(2)->and(($this->files)())->toBe(2)->and($ticket->exists)->toBeTrue();
});

it('runs without an attachments table', function () {
    Escalated::schema()->drop((new Attachment)->getTable());

    $this->artisan('escalated:purge-expired')->expectsOutputToContain('Purge complete.')->assertSuccessful();
})->skip(fn () => Escalated::db()->getDriverName() !== 'sqlite', 'Dropping a table ends the test transaction on MySQL.');

<?php

use Escalated\Laravel\Mail\Adapters\ImapAdapter;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\InboundEmailService;

/** An IMAP mailbox held in memory: message number => message, or null for one that cannot be read. */
class MailboxInMemory extends ImapAdapter
{
    public array $fetched = [];

    public array $seen = [];

    public function __construct(public array $mailbox) {}

    public function available(): bool
    {
        return true;
    }

    protected function connect(): mixed
    {
        return true;
    }

    protected function disconnect(mixed $connection): void {}

    protected function unreadMessages(mixed $connection): array
    {
        return array_values(array_diff(array_keys($this->mailbox), $this->seen));
    }

    protected function parseImapMessage($connection, int $messageNum): ?InboundMessage
    {
        $this->fetched[] = $messageNum;

        return $this->mailbox[$messageNum];
    }

    protected function markSeen(mixed $connection, int $messageNum): void
    {
        $this->seen[] = $messageNum;
    }
}

function mailboxOf(int $count): MailboxInMemory
{
    $messages = [];
    for ($i = 1; $i <= $count; $i++) {
        $messages[$i] = new InboundMessage("c{$i}@example.net", null, 'support@example.com', "Mail {$i}", 'Hello', null, "<m{$i}@example.net>");
    }
    $mailbox = new MailboxInMemory($messages);
    app()->instance(ImapAdapter::class, $mailbox);

    return $mailbox;
}

beforeEach(function () {
    config([
        'escalated.inbound_email.enabled' => true,
        'escalated.inbound_email.adapter' => 'imap',
        'escalated.inbound_email.imap.host' => 'imap.example.com',
    ]);
});

it('downloads no more than the limit and leaves the rest unread for the next run', function () {
    $mailbox = mailboxOf(3);

    $this->artisan('escalated:poll-imap', ['--limit' => 2])->assertSuccessful();
    expect($mailbox->fetched)->toBe([1, 2])->and($mailbox->seen)->toBe([1, 2])->and(Ticket::count())->toBe(2);

    $this->artisan('escalated:poll-imap', ['--limit' => 2])->assertSuccessful();
    expect($mailbox->seen)->toBe([1, 2, 3])->and(Ticket::count())->toBe(3);
});

it('leaves mail unread on a dry run', function () {
    $mailbox = mailboxOf(2);

    $this->artisan('escalated:poll-imap', ['--dry-run' => true])->assertSuccessful();

    expect($mailbox->fetched)->toBe([1, 2])->and($mailbox->seen)->toBe([])->and(InboundEmail::count())->toBe(0);
});

it('marks a message read only after it was processed', function () {
    $mailbox = mailboxOf(1);
    $this->mock(InboundEmailService::class, function ($mock) use ($mailbox) {
        $mock->shouldReceive('process')->once()->andReturnUsing(function () use ($mailbox) {
            expect($mailbox->seen)->toBe([]);

            return InboundEmail::create(['from_email' => 'a@example.net', 'to_email' => 'b@example.com', 'subject' => 's', 'adapter' => 'imap', 'status' => 'failed']);
        });
    });

    $this->artisan('escalated:poll-imap')->assertFailed();

    expect($mailbox->seen)->toBe([1]);
});

it('records a message it cannot read as failed and moves on', function () {
    $mailbox = mailboxOf(2);
    $mailbox->mailbox[1] = null;

    $this->artisan('escalated:poll-imap', ['--limit' => 2])->assertFailed();

    expect($mailbox->seen)->toBe([1, 2])
        ->and(InboundEmail::where('status', 'failed')->count())->toBe(1)
        ->and(Ticket::count())->toBe(1);
});

it('offers a message again when nothing could be recorded or it is still pending', function () {
    $mailbox = mailboxOf(2);
    $pending = InboundEmail::create(['message_id' => '<m2@example.net>', 'from_email' => 'c2@example.net', 'to_email' => 'support@example.com', 'subject' => 's', 'adapter' => 'imap', 'status' => 'pending']);
    $this->mock(InboundEmailService::class, function ($mock) use ($pending) {
        $mock->shouldReceive('process')->andReturnUsing(fn ($message) => $message->subject === 'Mail 2' ? $pending : throw new RuntimeException('database is gone'));
        $mock->shouldReceive('recordUnreadable')->andThrow(new RuntimeException('database is gone'));
    });

    $this->artisan('escalated:poll-imap')->assertFailed();

    expect($mailbox->seen)->toBe([]);
});

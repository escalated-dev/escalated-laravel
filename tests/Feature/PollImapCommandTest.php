<?php

use Escalated\Laravel\Exceptions\MailboxLostException;
use Escalated\Laravel\Mail\Adapters\ImapAdapter;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;

/** An IMAP mailbox held in memory: UID => message, or null for one that cannot be read. */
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

    protected function uidValidity(mixed $connection): ?int
    {
        return 7;
    }

    protected function parseImapMessage($connection, int $uid): ?InboundMessage
    {
        $this->fetched[] = $uid;

        return $this->mailbox[$uid];
    }

    protected function markSeen(mixed $connection, int $uid): void
    {
        $this->seen[] = $uid;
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

it('records which mailbox message could not be read', function () {
    $mailbox = mailboxOf(2);
    $mailbox->mailbox = [101 => null, 102 => null];

    $this->artisan('escalated:poll-imap')->assertFailed();

    expect(InboundEmail::orderBy('id')->pluck('error_message')->all())->toBe([
        'IMAP UID 101, UIDVALIDITY 7: The message has no readable header.',
        'IMAP UID 102, UIDVALIDITY 7: The message has no readable header.',
    ]);
});

it('records a message whose addresses are not valid text and moves on', function () {
    $mailbox = mailboxOf(2);
    $mailbox->mailbox[1] = new InboundMessage("caf\xE9\0@example.net", null, "b\xFFx@example.com", "\xE9", 'Hello', null);
    $service = $this->partialMock(InboundEmailService::class);
    $service->shouldReceive('process')->andThrow(new RuntimeException("Incorrect string value \xE9"));

    $this->artisan('escalated:poll-imap', ['--limit' => 1])->assertFailed();

    $record = InboundEmail::sole();
    expect($mailbox->seen)->toBe([1])
        ->and($record->from_email)->toBe('caf?@example.net')
        ->and($record->to_email)->toBe('b?x@example.com')
        ->and($record->subject)->toBe('?')
        ->and($record->error_message)->toBe('IMAP UID 1, UIDVALIDITY 7: Incorrect string value ?');
});

it('does not poll a mailbox that another run is still polling', function () {
    $mailbox = mailboxOf(1);
    $second = new MailboxInMemory($mailbox->mailbox);

    $mailbox->poll(function () use ($second) {
        app()->instance(ImapAdapter::class, $second);
        $this->artisan('escalated:poll-imap')->expectsOutputToContain('still being polled')->assertSuccessful();
        expect($second->fetchMessages())->toBe([]);

        return true;
    });
    expect($second->fetched)->toBe([])->and(Ticket::count())->toBe(0);

    $this->artisan('escalated:poll-imap')->assertSuccessful();
    expect($second->seen)->toBe([1]);
});

it('polls two different mailboxes at once', function () {
    $mailbox = mailboxOf(1);
    $second = new MailboxInMemory($mailbox->mailbox);

    $mailbox->poll(function () use ($second) {
        config(['escalated.inbound_email.imap.mailbox' => 'Sales']);

        return $second->poll(fn () => true) === 1;
    });

    expect($second->seen)->toBe([1]);
});

it('keeps the mailbox to itself for as long as a slow run takes', function () {
    $mailbox = mailboxOf(4);
    $second = new MailboxInMemory($mailbox->mailbox);

    $mailbox->poll(function () use ($second) {
        $this->travel(10)->minutes();
        expect($second->fetchMessages())->toBe([]);

        return true;
    });

    expect($mailbox->seen)->toBe([1, 2, 3, 4])->and($second->fetched)->toBe([]);
});

it('lets another run take over from one that stopped responding', function () {
    $mailbox = mailboxOf(2);
    $second = new MailboxInMemory($mailbox->mailbox);

    expect(fn () => $mailbox->poll(function () use ($second) {
        $this->travel(16)->minutes();
        expect($second->fetchMessages())->toHaveCount(2);

        return true;
    }))->toThrow(MailboxLostException::class);

    // The first run no longer holds the mailbox, so it takes nothing more.
    expect($mailbox->fetched)->toBe([1]);
});

it('fails with a warning when it loses the mailbox before it is done', function () {
    $mailbox = mailboxOf(2);
    $this->partialMock(InboundEmailService::class)->shouldReceive('process')->once()->andReturnUsing(function () {
        $this->travel(16)->minutes();

        return InboundEmail::create(['from_email' => 'a@example.net', 'to_email' => 'b@example.com', 'subject' => 's', 'adapter' => 'imap', 'status' => 'processed']);
    });

    $this->artisan('escalated:poll-imap')
        ->expectsOutputToContain('Stopped early: 1 processed, 0 failed')
        ->assertFailed();

    expect($mailbox->seen)->toBe([1]);
});

it('returns the messages it already marked read when it loses the mailbox', function () {
    $mailbox = mailboxOf(2);
    $slow = new class($mailbox->mailbox) extends MailboxInMemory
    {
        protected function markSeen(mixed $connection, int $uid): void
        {
            parent::markSeen($connection, $uid);
            test()->travel(16)->minutes();
        }
    };

    expect($slow->fetchMessages())->toHaveCount(1)->and($slow->seen)->toBe([1]);
});

/** The default cache, able to fail on writes. */
class FailingCache extends ArrayStore
{
    public bool $drops = false;

    public bool $throws = false;

    public function put($key, $value, $seconds)
    {
        throw_if($this->throws, RuntimeException::class, 'cache is gone');

        return ! $this->drops && parent::put($key, $value, $seconds);
    }

    public static function use(): self
    {
        $store = new self;
        Cache::extend('failing', fn () => Cache::repository($store));
        config(['cache.default' => 'failing', 'cache.stores.failing' => ['driver' => 'failing']]);

        return $store;
    }
}

it('returns the messages it already marked read when the cache fails', function () {
    $cache = FailingCache::use();
    $mailbox = new class(mailboxOf(2)->mailbox) extends MailboxInMemory
    {
        public FailingCache $cache;

        protected function markSeen(mixed $connection, int $uid): void
        {
            parent::markSeen($connection, $uid);
            $this->cache->throws = true;
        }
    };
    $mailbox->cache = $cache;

    expect($mailbox->fetchMessages())->toHaveCount(1)->and($mailbox->seen)->toBe([1]);
});

it('names the cache error that made it stop', function () {
    $cache = FailingCache::use();
    mailboxOf(2);
    $this->partialMock(InboundEmailService::class)->shouldReceive('process')->once()->andReturnUsing(function () use ($cache) {
        $cache->throws = true;

        return InboundEmail::create(['from_email' => 'a@example.net', 'to_email' => 'b@example.com', 'subject' => 's', 'adapter' => 'imap', 'status' => 'processed']);
    });

    $this->artisan('escalated:poll-imap')->expectsOutputToContain('cache is gone')->assertFailed();
});

it('fails, and does not say the mailbox is busy, when the cache keeps no hold', function () {
    FailingCache::use()->drops = true;
    $mailbox = mailboxOf(1);

    $this->artisan('escalated:poll-imap')->expectsOutputToContain('cache store')->assertFailed();

    expect($mailbox->fetched)->toBe([]);
});

it('refuses a limit that is not a positive number', function (string $limit) {
    $mailbox = mailboxOf(2);

    $this->artisan('escalated:poll-imap', ['--limit' => $limit])
        ->expectsOutputToContain('--limit must be a whole number of 1 or more')
        ->doesntExpectOutputToContain('Connecting')
        ->assertFailed();

    expect($mailbox->fetched)->toBe([]);
})->with(['0', '-1', 'ten', '1.5', '5x', '']);

it('releases the mailbox when a run fails', function () {
    $mailbox = mailboxOf(1);

    expect(fn () => $mailbox->poll(fn () => throw new RuntimeException('stopped')))->toThrow(RuntimeException::class, 'stopped')
        ->and($mailbox->fetchMessages())->toHaveCount(1);
});

it('polls without a lock when the cache keeps nothing', function () {
    config(['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']]);

    expect(mailboxOf(2)->fetchMessages())->toHaveCount(2);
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

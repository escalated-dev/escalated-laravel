<?php

namespace Escalated\Laravel\Mail;

use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets one poll at a time read a mailbox, on every server that shares the
 * cache store. The poll renews its hold before each step, so a slow run keeps
 * it, and a run that died loses it after HOLD_MINUTES.
 */
final class MailboxLock
{
    /** Longer than downloading or handling one message takes. */
    public const HOLD_MINUTES = 15;

    private readonly string $key;

    private readonly string $owner;

    /** @param  list<string>  $mailbox  What identifies the mailbox: host, port, user, folder. */
    public function __construct(array $mailbox)
    {
        $this->key = 'escalated:imap-poll:'.hash('sha256', (string) json_encode($mailbox, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->owner = Str::random(40);
    }

    /** Take the mailbox; false when another run holds it. */
    public function acquire(): bool
    {
        return $this->hold(null);
    }

    /** Extend the hold; false when it ran out, as another run may have read the mailbox since. */
    public function renew(): bool
    {
        return $this->hold($this->owner);
    }

    public function release(): void
    {
        $this->guarded(fn () => Cache::get($this->key) === $this->owner && Cache::forget($this->key));
    }

    private function hold(?string $expectedOwner): bool
    {
        // A cache that keeps nothing cannot hold a lock; poll as before.
        if (Cache::getStore() instanceof NullStore) {
            return true;
        }

        return $this->guarded(fn () => Cache::get($this->key) === $expectedOwner
            && Cache::put($this->key, $this->owner, now()->addMinutes(self::HOLD_MINUTES)));
    }

    /** Run the check and the write as one step, where the store has locks. */
    private function guarded(callable $callback): bool
    {
        if (! Cache::getStore() instanceof LockProvider) {
            return $callback();
        }

        try {
            return Cache::lock($this->key.':guard', 10)->block(5, $callback);
        } catch (LockTimeoutException) {
            return false;
        }
    }
}

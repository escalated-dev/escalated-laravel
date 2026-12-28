<?php

namespace Escalated\Laravel\Mail;

use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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

    private const SETTLE_MICROSECONDS = 200000;

    private readonly string $key;

    private readonly string $owner;

    /** @param  list<string>  $mailbox  What identifies the mailbox: host, port, user, folder. */
    public function __construct(array $mailbox)
    {
        $this->key = 'escalated:imap-poll:'.hash('sha256', (string) json_encode($mailbox, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->owner = Str::random(40);
    }

    /**
     * Take the mailbox; false when another run holds it.
     *
     * @throws \RuntimeException When the cache store does not keep the hold.
     */
    public function acquire(): bool
    {
        // A cache that keeps nothing by design cannot hold a lock; poll without one.
        if (Cache::getStore() instanceof NullStore) {
            return true;
        }

        return $this->guarded(function () {
            if (! $this->hasLocks()) {
                Cache::add($this->key, $this->owner, $this->expiry());
                // Two runs can both find the key free here. The later write
                // stays, so wait for it before looking at who holds the key.
                usleep(self::SETTLE_MICROSECONDS);
            } elseif (Cache::get($this->key) === null) {
                Cache::put($this->key, $this->owner, $this->expiry());
            }

            // Read back: some stores report a write that changed nothing as failed.
            $holder = Cache::get($this->key);
            if ($holder === null) {
                throw new \RuntimeException('The cache store did not keep the hold on the mailbox. Check the default cache store.');
            }

            return $holder === $this->owner;
        });
    }

    /** Extend the hold; false when it ran out, as another run may have read the mailbox since. */
    public function renew(): bool
    {
        if (Cache::getStore() instanceof NullStore) {
            return true;
        }

        return $this->guarded(function () {
            if (Cache::get($this->key) !== $this->owner) {
                return false;
            }
            Cache::put($this->key, $this->owner, $this->expiry());

            return Cache::get($this->key) === $this->owner;
        });
    }

    public function release(): void
    {
        $this->guarded(fn () => Cache::get($this->key) === $this->owner && Cache::forget($this->key));
    }

    private function expiry(): \DateTimeInterface
    {
        return now()->addMinutes(self::HOLD_MINUTES);
    }

    /** Of Laravel's own stores, apc, session and storage have no locks. */
    private function hasLocks(): bool
    {
        return Cache::getStore() instanceof LockProvider;
    }

    /** Run the check and the write as one step, where the store has locks. */
    private function guarded(callable $callback): bool
    {
        if (! $this->hasLocks()) {
            return $callback();
        }

        try {
            return Cache::lock($this->key.':guard', 10)->block(5, $callback);
        } catch (LockTimeoutException) {
            Log::warning('Escalated: The cache lock that guards the IMAP poll is not free.');

            return Cache::get($this->key) === $this->owner;
        }
    }
}

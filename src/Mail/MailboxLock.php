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
     * @throws \RuntimeException When it is not taken and nobody holds it: the cache store failed.
     */
    public function acquire(): bool
    {
        $held = null;
        if ($this->keepsNothing() || $this->guarded(function () use (&$held) {
            if (Cache::add($this->key, $this->value(), $this->expiry())) {
                return true;
            }
            // Under the guard, so the holder cannot let go in between.
            $held = Cache::get($this->key) !== null;

            return false;
        })) {
            return true;
        }

        return $held ?? Cache::get($this->key) !== null
            ? false
            : throw new \RuntimeException('The cache store did not keep the hold on the mailbox. Check the default cache store.');
    }

    /** Extend the hold; false when it ran out, as another run may have read the mailbox since. */
    public function renew(): bool
    {
        return $this->keepsNothing()
            || $this->guarded(fn () => $this->isOurs() && Cache::put($this->key, $this->value(), $this->expiry()));
    }

    public function release(): void
    {
        $this->guarded(fn () => $this->isOurs() && Cache::forget($this->key));
    }

    /** A cache that keeps nothing by design cannot hold a lock; poll without one. */
    private function keepsNothing(): bool
    {
        return Cache::getStore() instanceof NullStore;
    }

    /** Different for every write, as some stores report a write that changed nothing as failed. */
    private function value(): string
    {
        return $this->owner.'|'.Str::random(16);
    }

    /** Whether this run wrote the stored value, with whichever random part. */
    private function isOurs(): bool
    {
        return str_starts_with((string) Cache::get($this->key), $this->owner.'|');
    }

    private function expiry(): \DateTimeInterface
    {
        return now()->addMinutes(self::HOLD_MINUTES);
    }

    /**
     * Run the check and the write as one step. The apc, session and storage
     * stores have no locks, so there it is only the best effort they allow.
     */
    private function guarded(callable $callback): bool
    {
        if (! Cache::getStore() instanceof LockProvider) {
            return $callback();
        }

        try {
            return Cache::lock($this->key.':guard', 10)->block(5, $callback);
        } catch (LockTimeoutException) {
            Log::warning('Escalated: The cache lock that guards the IMAP poll is not free.');

            return false;
        }
    }
}

<?php

namespace Escalated\Laravel\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Limits on failed mobile sign-ins:
 *
 * - per email address and IP, a few a minute;
 * - per email address from everywhere, a much higher number an hour, so many
 *   addresses cannot share the work. An address that has signed in to the
 *   account before is not held to this one, so failures elsewhere do not
 *   lock its owner out there.
 *
 * An IPv6 client counts by its /64 network in both, as devices change their
 * address within it.
 */
class MobileLoginLimiter
{
    public const FAILURES_PER_MINUTE = 5;

    public const EMAIL_FAILURES_PER_HOUR = 500;

    /** Seconds an address that signed in is remembered. */
    public const KNOWN_FOR = 30 * 86400;

    public function __construct(protected RateLimiter $limiter) {}

    /**
     * Count an attempt. Seconds to wait when it is over a limit, else null.
     * Counted before the password is checked, so parallel attempts cannot
     * all pass on the same count; succeeded() takes it off again.
     */
    public function attempt(string $email, ?string $ip): ?int
    {
        $pair = $this->key('pair', $email, $ip);
        if ($this->limiter->hit($pair, 60) > self::FAILURES_PER_MINUTE) {
            return $this->limiter->availableIn($pair);
        }

        $all = $this->key('email', $email);
        if ($this->limiter->hit($all, 3600) > self::EMAIL_FAILURES_PER_HOUR
            && ! Cache::has($this->key('known', $email, $ip))) {
            $this->release($all);

            return $this->limiter->availableIn($all);
        }

        return null;
    }

    public function succeeded(string $email, ?string $ip): void
    {
        $this->limiter->clear($this->key('pair', $email, $ip));
        $this->release($this->key('email', $email));
        // put(), not a limiter hit, which would keep the first expiry.
        Cache::put($this->key('known', $email, $ip), true, self::KNOWN_FOR);
    }

    private function release(string $key): void
    {
        // The count may have expired since the attempt.
        if ($this->limiter->attempts($key) > 0) {
            $this->limiter->decrement($key, 3600);
        }
    }

    private function key(string $kind, string $email, ?string $ip = null): string
    {
        return "escalated_mobile_login:{$kind}:".hash('sha256', Str::lower($email).'|'.ClientAddress::key($ip));
    }
}

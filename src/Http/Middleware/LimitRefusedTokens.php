<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits, per IP, requests the token check refuses (401). Runs before
 * AuthenticateApiToken on routes whose ApiRateLimit counts per token. Only
 * refused requests are counted or answered 429, so a client sending bad
 * tokens does not stop others behind the same address.
 */
class LimitRefusedTokens
{
    public function __construct(protected RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        $key = 'escalated_api_refused:'.$request->ip();
        if ($this->limiter->hit($key, 60) <= (int) config('escalated.api.rate_limit', 60)) {
            return $response;
        }

        $retryAfter = $this->limiter->availableIn($key);

        return response()->json(['message' => 'Too many requests.', 'retry_after' => $retryAfter], 429)
            ->withHeaders(['Retry-After' => $retryAfter]);
    }
}

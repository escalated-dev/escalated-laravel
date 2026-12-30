<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Support\ClientAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits, per IP, requests the token check refuses (401 or 403). Runs before
 * AuthenticateApiToken, and before ResolveTenant, which checks the token in
 * tenant mode (see the middleware priority in the service provider). Only
 * refused requests are counted or answered 429, so a client sending bad
 * tokens does not stop others behind the same address. That takes a token
 * lookup for every request, but over the limit refusals are not logged.
 */
class LimitRefusedTokens
{
    /** Request attribute: this IP is over the limit, so do not log a refusal. */
    public const OVER_LIMIT = 'escalated_refused_over_limit';

    /** Request attribute: refused for another reason than its token, so do not count it. */
    public const NOT_A_TOKEN_REFUSAL = 'escalated_not_a_token_refusal';

    public function __construct(protected RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'escalated_api_refused:'.ClientAddress::key($request->ip());
        $limit = (int) config('escalated.api.rate_limit', 60);
        if ($this->limiter->tooManyAttempts($key, $limit)) {
            $request->attributes->set(self::OVER_LIMIT, true);
        }

        $response = $next($request);

        // `api_token` is set once the token is accepted; a 403 after that is
        // the application's answer.
        if (! in_array($response->getStatusCode(), [401, 403], true) || $request->attributes->has('api_token')
            || $request->attributes->has(self::NOT_A_TOKEN_REFUSAL)) {
            return $response;
        }

        if ($this->limiter->hit($key, 60) <= $limit) {
            return $response;
        }

        $retryAfter = $this->limiter->availableIn($key);

        return response()->json(['message' => 'Too many requests.', 'retry_after' => $retryAfter], 429)
            ->withHeaders(['Retry-After' => $retryAfter]);
    }
}

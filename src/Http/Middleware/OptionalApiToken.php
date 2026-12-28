<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs the request in when it carries a valid API token and lets every other
 * request through anonymously. A route that may turn out to need a token
 * checks the `api_token` request attribute, which only a valid token sets.
 */
class OptionalApiToken
{
    /** Request attribute: ResolveTenant refused the token, so it is not tried again. */
    public const REFUSED = 'escalated_optional_token_refused';

    public function __construct(protected AuthenticateApiToken $authenticator) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() && ! $request->attributes->get(self::REFUSED)) {
            // Sets the user and `api_token` on success. A refusal is not
            // returned: the request goes on without either.
            $this->authenticator->handle($request, fn () => response()->noContent());
        }

        return $next($request);
    }
}

<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Support\StaffAccess;
use Illuminate\Database\Eloquent\Model;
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

    /** Request attribute: the token and owner ResolveTenant checked. */
    public const CHECKED = 'escalated_optional_token_checked';

    public function __construct(protected AuthenticateApiToken $authenticator) {}

    /**
     * Whether the token may identify its owner here: as a customer, or as
     * staff who still are. ResolveTenant asks before it takes the tenant from
     * the token.
     */
    public static function accepts(ApiToken $token, mixed $owner): bool
    {
        return $token->kind !== McpSettings::TOKEN_KIND && ($token->hasAbility('customer')
            || ($token->hasAbility('agent') && StaffAccess::isAgent($owner))
            || ($token->hasAbility('admin') && StaffAccess::isAdmin($owner)));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $checked = $request->attributes->get(self::CHECKED) ?? $this->check($request);
        if ($checked) {
            // Sets the user and `api_token`, and records the token's use.
            $this->authenticator->signIn($request, ...$checked);
        }

        return $next($request);
    }

    /** @return array{ApiToken, Model}|null */
    private function check(Request $request): ?array
    {
        $bearer = $request->attributes->get(self::REFUSED) ? null : AuthenticateApiToken::bearer($request);
        $token = $bearer ? ApiToken::findByPlainText($bearer) : null;
        $owner = $token && ! $token->isExpired() ? $token->tokenable : null;

        return $owner && self::accepts($token, $owner) ? [$token, $owner] : null;
    }
}

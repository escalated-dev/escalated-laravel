<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        if (! $context->enabled()) {
            return $next($request);
        }

        $context->set(null);
        try {
            if ($request->route()?->getName() === 'escalated.attachments.download'
                && ($guard = config('escalated.storage.download_guard'))) {
                $request->setUserResolver(fn () => Auth::guard($guard)->user());
            }
            $middleware = collect($request->route()?->gatherMiddleware() ?? [])->filter(fn ($middleware) => is_string($middleware));
            $requiresToken = $middleware->contains(fn ($middleware) => str_starts_with($middleware, AuthenticateApiToken::class));
            $optionalToken = ! $requiresToken && $middleware->contains(OptionalApiToken::class);
            $anonymous = $request->getUserResolver();
            $bearer = $request->bearerToken();
            $tokenTenant = null;
            if ($requiresToken || ($bearer && $request->route()?->getName() === 'escalated.attachments.download')) {
                $tokenTenant = $this->tokenTenant($request, $context);
            } elseif ($optionalToken && $bearer) {
                try {
                    $tokenTenant = $this->tokenTenant($request, $context, allowMcp: false);
                } catch (HttpExceptionInterface) {
                    // The request stays anonymous.
                    $context->set(null);
                    $request->attributes->set(OptionalApiToken::REFUSED, true);
                }
            }

            $hostTenant = $context->resolver()->resolve($request);
            if ($optionalToken && $tokenTenant !== null && $hostTenant !== null && (string) $hostTenant !== $tokenTenant) {
                // The token belongs to another account, so it says nothing here.
                $request->setUserResolver($anonymous);
                $request->attributes->set(OptionalApiToken::REFUSED, true);
                $context->set(null);
                $tokenTenant = null;
                $hostTenant = $context->resolver()->resolve($request);
            }
            if ($tokenTenant !== null && $hostTenant !== null) {
                abort_unless((string) $hostTenant === $tokenTenant, 403);
            }
            $context->set($hostTenant ?? $tokenTenant);
            $context->id(); // Missing host routing/context always fails closed.
            if ($request->user() !== null) {
                abort_unless($request->user() instanceof Model && $context->canAccess($request->user()), 403);
            }

            return $next($request);
        } finally {
            $context->set(null);
        }
    }

    /**
     * Sign the request in as the owner of its bearer token and return the
     * token's tenant. Aborts when the token is not usable. Pass $allowMcp
     * false where nothing after this refuses the whole request for an MCP token.
     */
    private function tokenTenant(Request $request, TenantContext $context, bool $allowMcp = true): string
    {
        $bearer = $request->bearerToken();
        abort_unless(is_string($bearer) && $bearer !== '', 401);
        // The only unscoped token read: an opaque credential hash, never
        // a user-supplied tenant ID or an ordinary token-list query.
        $row = Escalated::db()->table(Escalated::table('api_tokens'))
            ->where('token', hash('sha256', $bearer))->first();
        abort_unless($row, 401);
        $token = (new ApiToken)->newFromBuilder((array) $row);
        abort_if($token->isExpired(), 401);
        abort_if(! $allowMcp && $token->kind === McpSettings::TOKEN_KIND, 403);
        $context->set($token->tenant_id);
        $tenant = $context->id();
        $owner = $token->tokenable;
        abort_unless($owner instanceof Model && $context->canAccess($owner), 403);
        $request->setUserResolver(fn () => $owner);

        return $tenant;
    }
}

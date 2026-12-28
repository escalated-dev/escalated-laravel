<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $token = $this->extractToken($request);

        if (! $token) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $apiToken = ApiToken::findByPlainText($token);

        if (! $apiToken) {
            $this->logRefusal($request, 'API authentication failed: invalid token', [
                'ip' => $request->ip(),
                'path' => $request->path(),
            ]);

            return response()->json(['message' => 'Invalid token.'], 401);
        }

        if ($apiToken->isExpired()) {
            $this->logRefusal($request, 'API authentication failed: expired token', [
                'token_id' => $apiToken->id,
                'token_name' => $apiToken->name,
                'ip' => $request->ip(),
                'expired_at' => $apiToken->expires_at->toIso8601String(),
            ]);

            return response()->json(['message' => 'Token has expired.'], 401);
        }

        // A token made on the "Connect an AI assistant" page works only on
        // the MCP endpoint (and may revoke itself), so the assistant holding
        // it cannot go around the admin's MCP settings through the REST API.
        if ($apiToken->kind === McpSettings::TOKEN_KIND
            && ! in_array($request->route()?->getName(), ['escalated.api.mcp', 'escalated.api.auth.revoke'], true)) {
            return response()->json(['message' => 'This token only works with the MCP endpoint.'], 403);
        }

        if ($ability && ! $apiToken->hasAbility($ability)) {
            return response()->json(['message' => 'Insufficient permissions.'], 403);
        }

        $user = $apiToken->tokenable;

        if (! $user) {
            $this->logRefusal($request, 'API authentication failed: token owner not found', [
                'token_id' => $apiToken->id,
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Token owner not found.'], 401);
        }

        if (in_array($ability, ['agent', 'admin'], true)) {
            if (! StaffAccess::isAgent($user)) {
                $this->logRefusal($request, 'API authentication failed: user no longer has agent access', [
                    'token_id' => $apiToken->id,
                    'user_id' => $user->getKey(),
                    'ip' => $request->ip(),
                ]);

                return response()->json(['message' => 'User no longer has agent access.'], 403);
            }
        }

        if ($ability === 'admin') {
            if (! StaffAccess::isAdmin($user)) {
                return response()->json(['message' => 'Insufficient permissions.'], 403);
            }
        }

        if (in_array($ability, ['agent', 'admin'], true)) {
            StaffAccess::ensureCanAct($request, $user);
        }

        // Throttle last_used_at updates to avoid a DB write on every request
        if (! $apiToken->last_used_at || $apiToken->last_used_at->diffInMinutes(now()) >= 5) {
            $apiToken->update([
                'last_used_at' => now(),
                'last_used_ip' => $request->ip(),
            ]);
        }

        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_token', $apiToken);

        return $next($request);
    }

    /** @param  array<string, mixed>  $context */
    protected function logRefusal(Request $request, string $message, array $context): void
    {
        if (! $request->attributes->get(LimitRefusedTokens::OVER_LIMIT)) {
            Log::warning($message, $context);
        }
    }

    protected function extractToken(Request $request): ?string
    {
        $header = $request->header('Authorization', '');

        if (str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }
}

<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Support\McpSettings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs before the token check on the MCP endpoint:
 *
 * - 404 while the admin has not turned the MCP server on, so an install
 *   that never enables it has no endpoint that answers.
 * - 403 for a browser Origin that is neither this app's nor listed in
 *   escalated.mcp.allowed_origins (the transport's DNS rebinding rule).
 *   Desktop and command-line clients send no Origin.
 * - A 401 from the token check gets `WWW-Authenticate: Bearer`.
 */
class GuardMcpEndpoint
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(McpSettings::enabled(), 404);

        $origin = $request->headers->get('Origin');
        if ($origin !== null && ! $this->originAllowed($origin, $request)) {
            $request->attributes->set(LimitRefusedTokens::NOT_A_TOKEN_REFUSAL, true);

            return response()->json(['message' => 'This origin may not use the MCP endpoint.'], 403);
        }

        $response = $next($request);

        if ($response->getStatusCode() === 401 && ! $response->headers->has('WWW-Authenticate')) {
            $response->headers->set('WWW-Authenticate', 'Bearer realm="escalated"');
        }

        return $response;
    }

    protected function originAllowed(string $origin, Request $request): bool
    {
        $origin = rtrim(strtolower($origin), '/');

        $allowed = array_merge(
            [$request->getSchemeAndHttpHost(), (string) config('app.url')],
            (array) config('escalated.mcp.allowed_origins', []),
        );

        foreach ($allowed as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            $parts = parse_url($candidate);
            if (! isset($parts['scheme'], $parts['host'])) {
                continue;
            }

            $normalised = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
            if ($normalised === $origin) {
                return true;
            }
        }

        return false;
    }
}

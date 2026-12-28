<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Must run around the session middleware, so it is first in the middleware
 * priority (see EscalatedServiceProvider). An identity provider's cross-site POST
 * arrives without the session cookie, so Laravel starts an empty session. Its
 * cookie would replace the one of the session that started the sign-in, so a
 * controller that has nothing to keep in it calls discard().
 */
class KeepBrowserSession
{
    protected const DISCARD = 'escalated.discard_new_session';

    public static function discard(Request $request, bool $discard = true): void
    {
        $request->attributes->set(self::DISCARD, $discard);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $session = (string) config('session.cookie');
        $hadSession = $request->cookies->has($session);
        $response = $next($request);

        if (! $hadSession && $request->attributes->get(self::DISCARD) === true) {
            // The cookie session driver keeps the data in a cookie named by the ID.
            $names = [$session, 'XSRF-TOKEN', $request->hasSession() ? $request->session()->getId() : $session];
            foreach ($response->headers->getCookies() as $cookie) {
                if (in_array($cookie->getName(), $names, true)) {
                    $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                }
            }
        }

        return $response;
    }
}

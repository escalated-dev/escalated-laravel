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
 * controller that has nothing to keep in it calls discard(). A step that does
 * not sign in does so too when the browser sent its session: its answer may
 * arrive after another request has signed in and replaced that session.
 */
class KeepBrowserSession
{
    protected const DISCARD = 'escalated.discard_new_session';

    /** Send no session cookie with the response. */
    public static function discard(Request $request): void
    {
        $request->attributes->set(self::DISCARD, true);
    }

    /** The session is in use after all. */
    public static function keep(Request $request): void
    {
        $request->attributes->remove(self::DISCARD);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $session = (string) config('session.cookie');
        $response = $next($request);

        if ($request->attributes->get(self::DISCARD) === true) {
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

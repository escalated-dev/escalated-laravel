<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Must run around the session middleware, so it is first in the middleware
 * priority (see EscalatedServiceProvider). An identity provider's cross-site POST
 * arrives without the session cookie, so Laravel starts an empty session. Its
 * cookie would replace the one of the session that started the sign-in. So the
 * routes in ANSWERS send no session cookie, unless they sign in and call keep().
 * That also holds when the browser sent its session: the answer may arrive after
 * another request has signed in and replaced that session.
 */
class KeepBrowserSession
{
    protected const DISCARD = 'escalated.discard_new_session';

    protected const ANSWERS = ['escalated.sso.saml.acs', 'escalated.sso.jwt.callback', 'escalated.sso.complete'];

    /** The session is in use after all. */
    public static function keep(Request $request): void
    {
        $request->attributes->remove(self::DISCARD);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $session = (string) config('session.cookie');
        if ($request->routeIs(...self::ANSWERS)) {
            $request->attributes->set(self::DISCARD, true);
            // Laravel notes the current URL in the session. Leave the token out.
            $request->server->set('QUERY_STRING', '');
        }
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

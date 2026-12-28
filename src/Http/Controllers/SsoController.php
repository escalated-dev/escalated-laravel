<?php

namespace Escalated\Laravel\Http\Controllers;

use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Http\Middleware\KeepBrowserSession;
use Escalated\Laravel\Services\SsoHandoff;
use Escalated\Laravel\Services\SsoService;
use Escalated\Laravel\Services\SsoUserResolver;
use Escalated\Laravel\Support\StaffAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sign-in through the SSO provider chosen in Admin > Settings > SSO.
 * Every route answers 404 unless escalated.access.sso is on (route
 * middleware) and the provider it serves is the chosen one.
 */
class SsoController extends Controller
{
    protected const OAUTH_STATE = 'escalated.sso.oauth_state';

    protected const OAUTH_PKCE = 'escalated.sso.oauth_pkce';

    protected const JWT_STATE_LENGTH = 40;

    public function __construct(
        protected SsoService $sso,
        protected SsoUserResolver $users,
        protected SsoHandoff $handoff,
    ) {}

    public function login(Request $request): RedirectResponse|Response
    {
        $provider = $this->sso->getProvider();
        abort_if($provider === 'none', 404);

        try {
            return match ($provider) {
                'saml' => redirect()->away($this->sso->samlLoginUrl()),
                'oauth' => $this->startOauth($request),
                'jwt' => $this->startJwt($request),
            };
        } catch (SsoException $e) {
            return $this->refuse($e);
        }
    }

    public function metadata(): Response
    {
        $this->requireProvider('saml');

        try {
            return response($this->sso->samlMetadata(), 200, ['Content-Type' => 'application/samlmetadata+xml']);
        } catch (SsoException $e) {
            Log::warning('Escalated SSO: '.$e->getMessage());

            return response('SAML metadata is not available.', $this->sso->samlAvailable() ? 500 : 503);
        }
    }

    public function samlAcs(Request $request): RedirectResponse|Response
    {
        $this->requireProvider('saml');

        $response = $this->text($request, 'SAMLResponse');

        try {
            $identity = $this->sso->validateSamlResponse($response);
            $requestId = $this->sso->samlRequestId($response);
        } catch (SsoException $e) {
            return $this->refuse($e);
        }

        // Without a request ID the IdP started the sign-in, which passes
        // validation only when allow_idp_initiated is on.
        return $requestId === null
            ? $this->signIn($request, fn () => $identity)
            : $this->handOff('saml', $requestId, $identity);
    }

    /** The second half of a SAML or JWT sign-in, in the browser that started it. */
    public function complete(Request $request): RedirectResponse|Response
    {
        $provider = $this->sso->getProvider();
        abort_unless(in_array($provider, ['saml', 'jwt'], true), 404);

        $token = $this->text($request, 'token');

        try {
            $opened = $this->handoff->open($request, $provider, $token);
        } catch (SsoException $e) {
            return $this->refuse($e);
        }

        return $this->signIn($request, fn () => $opened['identity'], $opened['destination']);
    }

    public function oauthCallback(Request $request): RedirectResponse|Response
    {
        $this->requireProvider('oauth');

        $state = (string) $request->session()->pull(self::OAUTH_STATE, '');
        $verifier = (string) $request->session()->pull(self::OAUTH_PKCE, '');

        return $this->signIn($request, function () use ($request, $state, $verifier) {
            if ($request->filled('error')) {
                throw new SsoException('OAuth refused: the provider returned '.$request->input('error').'.');
            }
            if ($state === '' || ! hash_equals($state, (string) $request->input('state', ''))) {
                throw new SsoException('OAuth refused: missing or mismatched state.');
            }
            if (! $request->filled('code') || $verifier === '') {
                throw new SsoException('OAuth refused: no authorization code or PKCE verifier.');
            }

            return $this->sso->oauthIdentity((string) $request->input('code'), $verifier);
        });
    }

    public function jwtCallback(Request $request): RedirectResponse|Response
    {
        $this->requireProvider('jwt');

        $token = $this->text($request, 'jwt');
        if (! $this->jwtNeedsState()) {
            return $this->signIn($request, fn () => $this->sso->validateJwtToken($token));
        }

        try {
            $state = $this->text($request, 'state');
            if (! preg_match('/\A[A-Za-z0-9]{'.self::JWT_STATE_LENGTH.'}\z/', $state)) {
                throw new SsoException('JWT refused: no state, or not one of ours. The identity provider must send the user back to return_to as it was given.');
            }

            // As in OAuth, the state need not be signed: it is random, and only
            // this browser and the identity provider know it.
            return $this->handOff('jwt', $state, $this->sso->validateJwtToken($token));
        } catch (SsoException $e) {
            return $this->refuse($e);
        }
    }

    protected function jwtNeedsState(): bool
    {
        return (bool) config('escalated.sso.jwt_require_state', false);
    }

    protected function startOauth(Request $request): RedirectResponse
    {
        $provider = $this->sso->oauthProvider();
        $url = $provider->getAuthorizationUrl();

        $request->session()->put(self::OAUTH_STATE, $provider->getState());
        $request->session()->put(self::OAUTH_PKCE, $provider->getPkceCode());

        return redirect()->away($url);
    }

    protected function startJwt(Request $request): RedirectResponse
    {
        $config = $this->sso->getConfig();
        $url = trim((string) ($config['sso_login_url'] ?: $config['sso_url']));

        if ($url === '') {
            throw new SsoException('JWT sign-in has no login URL configured.');
        }

        $parameters = [];
        if ($this->jwtNeedsState()) {
            $parameters['state'] = Str::random(self::JWT_STATE_LENGTH);
            $this->handoff->start($request, 'jwt', $parameters['state']);
        }
        $query = http_build_query(['return_to' => route('escalated.sso.jwt.callback', $parameters)]);

        return redirect()->away($url.(str_contains($url, '?') ? '&' : '?').$query);
    }

    /** @param  array{email: string, name: string, role: string}  $identity */
    protected function handOff(string $provider, string $id, array $identity): RedirectResponse|Response
    {
        $url = route('escalated.sso.complete', ['token' => $this->handoff->seal($provider, $id, $identity)]);

        if (strtolower((string) config('session.same_site')) !== 'strict') {
            return redirect()->to($url);
        }

        // A browser sends no Strict cookie on a redirect that began at the
        // identity provider, only when a page of this site opens the next one.
        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><title>Signing in</title>'
            .'<meta http-equiv="refresh" content="0;url='.e($url).'"></head><body><a href="'.e($url).'">Continue</a></body></html>')
            ->header('Cache-Control', 'no-store');
    }

    /** A parameter as text, or '' for a missing one or a list. */
    protected function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    /**
     * @param  callable(): array{email: string, name: string, role: string}  $identify
     * @param  string|null  $destination  where to go ('' for the dashboard), or null for the page noted in the session
     */
    protected function signIn(Request $request, callable $identify, ?string $destination = null): RedirectResponse|Response
    {
        try {
            $user = $this->users->resolve($identify());
        } catch (SsoException $e) {
            return $this->refuse($e);
        }

        KeepBrowserSession::keep($request);
        $guard = Auth::guard(config('escalated.sso.guard'));
        if (! $guard->check()) {
            // Laravel keeps this once for all guards, so it may be from an
            // account signed in through another one.
            $request->session()->forget('auth.password_confirmed_at');
        } elseif ((string) $guard->id() !== (string) $user->getAuthIdentifier()) {
            // Nothing of the previous account may carry over.
            $request->session()->invalidate();
        }
        $guard->login($user);
        $request->session()->regenerate();

        Log::info('Escalated SSO: signed in', ['user_id' => $user->getKey(), 'provider' => $this->sso->getProvider()]);

        if ($destination === null) {
            return redirect()->intended($this->home($user));
        }

        // The session may meanwhile note the page of another tab.
        if ($destination !== '' && $request->session()->get('url.intended') === $destination) {
            $request->session()->forget('url.intended');
        }

        return redirect()->to($destination ?: $this->home($user));
    }

    protected function home(mixed $user): string
    {
        if ($target = config('escalated.sso.redirect_to')) {
            return (string) $target;
        }

        if (StaffAccess::isAgent($user)) {
            return route('escalated.agent.dashboard');
        }

        return StaffAccess::isAdmin($user)
            ? route('escalated.admin.reports')
            : url(config('escalated.routes.prefix', 'support'));
    }

    protected function refuse(SsoException $e): Response
    {
        Log::warning('Escalated SSO: '.$e->getMessage());

        return response('Single sign-on failed. Contact your administrator.', 403);
    }

    protected function requireProvider(string $provider): void
    {
        abort_unless($this->sso->getProvider() === $provider, 404);
    }
}

<?php

use Escalated\Laravel\Contracts\TenantResolver;
use Escalated\Laravel\Database\Seeders\PermissionSeeder;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Services\SsoHandoff;
use Escalated\Laravel\Services\SsoMessageIds;
use Escalated\Laravel\Services\SsoService;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tests\Fixtures\TestTenantResolver;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Escalated\Laravel\Tests\Support\SamlIdp;
use Escalated\Laravel\Tests\TestDatabase;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/*
 * ADR 2026-10-29-configurable-access-features: SSO is an install-level switch
 * (escalated.access.sso). Off, the SSO settings screen and every sign-in route
 * answer 404. On, the provider chosen in the admin signs users in end to end,
 * with the checks the ADR lists for each provider.
 */

const SSO_JWT_SECRET = 'a-test-secret-that-is-long-enough-for-hs256-0123456789';

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    config(['app.url' => 'http://localhost']);
});

function ssoOn(string $provider, array $settings = []): void
{
    config(['escalated.access.sso' => true]);
    EscalatedSettings::set('sso_provider', $provider);
    foreach ($settings as $key => $value) {
        EscalatedSettings::set($key, $value);
    }
}

function ssoUser(string $email = 'person@example.com', array $attrs = []): TestUser
{
    return TestUser::create(array_merge([
        'name' => 'Person',
        'email' => $email,
        'password' => bcrypt('password'),
        'is_agent' => true,
    ], $attrs));
}

function samlOn(SamlIdp $idp): void
{
    ssoOn('saml', [
        'sso_entity_id' => $idp->entityId,
        'sso_login_url' => 'https://idp.example.test/sso',
        'sso_certificate' => $idp->certificate,
    ]);
}

/** Keep the sign-in cookies of a response, as the browser would. */
function ssoCookies($test, $response)
{
    foreach ($response->headers->getCookies() as $cookie) {
        if (str_starts_with($cookie->getName(), SsoHandoff::COOKIE_PREFIX)) {
            $cookie->isCleared()
                ? (function () use ($cookie) {
                    unset($this->defaultCookies[$cookie->getName()]);
                })->call($test)
                : $test->withCookie($cookie->getName(), $response->getCookie($cookie->getName())->getValue());
        }
    }
    Cookie::flushQueuedCookies();

    return $response;
}

/** Continue in a browser with no session and no cookies. */
function ssoOtherBrowser($test): void
{
    (function () {
        $this->defaultCookies = [];
    })->call($test);
    $test->flushSession();
}

/** A request of a browser that started a sign-in with this ID. */
function ssoStarted(string $provider, string $id): Request
{
    $request = Request::create('/');
    app(SsoHandoff::class)->start($request, $provider, $id);
    $cookie = collect(Cookie::getQueuedCookies())->last();
    $request->cookies->set($cookie->getName(), $cookie->getValue());
    Cookie::flushQueuedCookies();

    return $request;
}

/** Start a SAML sign-in and return the AuthnRequest ID it issued. */
function samlStart($test): string
{
    $location = ssoCookies($test, $test->get(route('escalated.sso.login')))->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith('https://idp.example.test/sso?SAMLRequest=');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $xml = gzinflate(base64_decode($query['SAMLRequest']));
    preg_match('/ID="([^"]+)"/', $xml, $m);

    return $m[1];
}

function samlPost($test, string $xml)
{
    return $test->post(route('escalated.sso.saml.acs'), ['SAMLResponse' => base64_encode($xml)]);
}

/** Follow the ACS or JWT callback to the page that signs in. */
function ssoComplete($test, $response)
{
    $location = (string) $response->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(route('escalated.sso.complete').'?token=');
    $test->assertGuest();

    return $test->get($location);
}

function jwtOn(): void
{
    ssoOn('jwt', [
        'sso_login_url' => 'https://idp.example.test/jwt',
        'sso_jwt_secret' => SSO_JWT_SECRET,
        'sso_jwt_algorithm' => 'HS256',
    ]);
}

function jwtToken(array $claims = [], string $secret = SSO_JWT_SECRET, string $alg = 'HS256'): string
{
    return JWT::encode(array_merge([
        'email' => 'person@example.com',
        'name' => 'Person',
        'aud' => 'http://localhost',
        'exp' => time() + 120,
        'iat' => time(),
        'jti' => Str::random(20),
    ], $claims), $secret, $alg);
}

// --- Switch ------------------------------------------------------------------

it('is off by default and hides every SSO route', function () {
    expect(config('escalated.access.sso'))->toBeFalse();
    EscalatedSettings::set('sso_provider', 'jwt');
    $admin = ssoUser('admin@example.com', ['is_admin' => true]);

    $this->actingAs($admin)->get(route('escalated.admin.settings.sso'))->assertNotFound();
    $this->actingAs($admin)->post(route('escalated.admin.settings.sso.update'), ['sso_provider' => 'none'])->assertNotFound();

    auth()->logout();
    $this->get(route('escalated.sso.login'))->assertNotFound();
    $this->get(route('escalated.sso.saml.metadata'))->assertNotFound();
    $this->post(route('escalated.sso.saml.acs'))->assertNotFound();
    $this->get(route('escalated.sso.oauth.callback'))->assertNotFound();
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken()]))->assertNotFound();
});

it('answers 404 for sign-in while the provider is none', function () {
    ssoOn('none');

    $this->get(route('escalated.sso.login'))->assertNotFound();
});

it('shares the switch and gives the settings page its endpoints', function () {
    ssoOn('saml');
    $admin = ssoUser('admin@example.com', ['is_admin' => true]);

    $this->actingAs($admin)->get(route('escalated.admin.settings.sso'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('escalated.features.sso', true)
            ->where('samlAvailable', true)
            ->where('endpoints.acs', route('escalated.sso.saml.acs'))
            ->where('endpoints.sp_entity_id', route('escalated.sso.saml.metadata'))
            ->where('endpoints.oauth_redirect', route('escalated.sso.oauth.callback'))
            ->where('endpoints.jwt_callback', route('escalated.sso.jwt.callback'))
            ->where('endpoints.login', route('escalated.sso.login')));
});

// --- SAML ----------------------------------------------------------------------

it('refuses SAML when the library disappears and recovers without reconfiguration', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $service = new class(app(SsoMessageIds::class)) extends SsoService
    {
        public bool $installed = true;

        public function samlAvailable(): bool
        {
            return $this->installed && parent::samlAvailable();
        }
    };
    $this->app->instance(SsoService::class, $service);
    $id = samlStart($this);
    $response = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), [
        'in_response_to' => $id,
        'attributes' => ['email' => $user->email],
    ]);
    $service->installed = false;

    $this->get(route('escalated.sso.login'))->assertForbidden()->assertDontSee('onelogin');
    $this->get(route('escalated.sso.saml.metadata'))->assertStatus(503)->assertDontSee('onelogin');
    samlPost($this, $response)->assertForbidden()->assertDontSee('onelogin');
    $this->assertGuest();
    expect(TestUser::count())->toBe(1)
        ->and(EscalatedSettings::get('sso_provider'))->toBe('saml')
        ->and(EscalatedSettings::get('sso_certificate'))->toBe($idp->certificate);

    $service->installed = true;
    $this->get(route('escalated.sso.saml.metadata'))->assertOk();
    samlStart($this);
});

it('signs in with a signed SAML assertion for its own request', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $id = samlStart($this);

    ssoComplete($this, samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), [
        'in_response_to' => $id,
        'attributes' => ['email' => 'Person@Example.com'],
    ])))->assertRedirect(route('escalated.agent.dashboard'));

    $this->assertAuthenticatedAs($user);
});

/** A SAML answer to this browser's own request, and the link it leads to. */
function samlLink($test, SamlIdp $idp): string
{
    return (string) samlPost($test, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), [
        'in_response_to' => samlStart($test),
    ]))->assertRedirect()->headers->get('Location');
}

it('finishes a SAML sign-in only in the browser that started it, once', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $link = samlLink($this, $idp);
    $cookies = (fn () => $this->defaultCookies)->call($this);
    expect($cookies)->toHaveCount(1);

    // Another browser, also with a sign-in of its own under way.
    ssoOtherBrowser($this);
    $this->get($link)->assertForbidden();
    samlStart($this);
    $this->get($link)->assertForbidden();
    $this->assertGuest();

    ssoOtherBrowser($this);
    $this->withCookies($cookies)->get($link)->assertRedirect();
    $this->assertAuthenticatedAs($user);

    // The same cookie again, as from a request sent at the same moment.
    auth()->logout();
    $this->get($link)->assertForbidden();
    $this->assertGuest();
});

it('keeps two SAML sign-ins of one browser apart', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $first = samlLink($this, $idp);
    $second = samlLink($this, $idp);

    $this->get($first)->assertRedirect();
    auth()->logout();
    $this->get($second)->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('refuses a sign-in link that expired, was changed or belongs to another provider or tenant', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();

    $this->get(route('escalated.sso.complete'))->assertForbidden();
    $this->get(route('escalated.sso.complete', ['token' => 'x']))->assertForbidden();
    $this->get(route('escalated.sso.complete', ['token' => Crypt::encryptString('null')]))->assertForbidden();

    $link = samlLink($this, $idp);
    EscalatedSettings::set('sso_provider', 'jwt');
    $this->get($link)->assertForbidden();
    EscalatedSettings::set('sso_provider', 'oauth');
    $this->get($link)->assertNotFound();

    $handoff = app(SsoHandoff::class);
    $identity = ['email' => 'person@example.com', 'name' => '', 'role' => ''];
    $browser = ssoStarted('saml', 'id');
    $sealed = $handoff->seal('saml', 'id', $identity);
    app()->instance(TenantResolver::class, new TestTenantResolver);
    config(['escalated.tenancy.enabled' => true]);
    app(TenantContext::class)->run('a', fn () => expect(fn () => $handoff->open($browser, 'saml', $sealed))->toThrow(SsoException::class, 'something else'));
    config(['escalated.tenancy.enabled' => false]);
    $expired = Crypt::encryptString(json_encode(['expires' => time() - 1] + json_decode(Crypt::decryptString($sealed), true)));
    expect(fn () => $handoff->open($browser, 'saml', $expired))->toThrow(SsoException::class, 'expired')
        ->and($handoff->open($browser, 'saml', $sealed)['identity'])->toBe($identity);
    $this->assertGuest();
});

it('leaves the session cookie of the browser alone when the IdP posts without it', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $names = fn ($response) => array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
    $answer = fn (?string $id) => $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => $id]);

    expect($names(samlPost($this, $answer(samlStart($this)))->assertRedirect()))->toBe([])
        ->and($names(samlPost($this, $answer('_unknown'))->assertForbidden()))->toBe([]);

    // Here the sign-in happens in the new session, so its cookie is needed.
    config(['escalated.sso.allow_idp_initiated' => true]);
    expect($names(samlPost($this, $answer(null))->assertRedirect()))->toContain(config('session.cookie'));
});

it('leaves no session data cookie behind with the cookie session driver', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    config(['session.driver' => 'cookie']);

    expect(samlPost($this, 'x')->assertForbidden()->headers->getCookies())->toBe([]);
});

it('does not take a sign-in started for one provider or tenant for another', function () {
    $handoff = app(SsoHandoff::class);
    $identity = ['email' => 'person@example.com', 'name' => '', 'role' => ''];
    expect(fn () => $handoff->open(ssoStarted('saml', 'one'), 'jwt', $handoff->seal('jwt', 'one', $identity)))->toThrow(SsoException::class, 'did not start');

    app()->instance(TenantResolver::class, new TestTenantResolver);
    config(['escalated.tenancy.enabled' => true]);
    $tenants = app(TenantContext::class);
    $browser = $tenants->run('a', fn () => ssoStarted('jwt', 'two'));
    $tenants->run('b', fn () => expect(fn () => $handoff->open($browser, 'jwt', $handoff->seal('jwt', 'two', $identity)))->toThrow(SsoException::class, 'did not start'));
});

it('signs in with SAML and JWT in tenant mode, with message IDs of each tenant kept apart', function () {
    $idp = new SamlIdp;
    $a = ssoUser();
    $b = ssoUser('other@example.com');
    $resolver = new TestTenantResolver;
    $resolver->members = ['a' => [$a->id], 'b' => [$b->id]];
    app()->instance(TenantResolver::class, $resolver);
    config(['escalated.tenancy.enabled' => true]);
    $tenants = app(TenantContext::class);

    $resolver->selected = 'a';
    $tenants->run('a', fn () => samlOn($idp));
    $id = samlStart($this);
    ssoComplete($this, samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => $id])))->assertRedirect();
    $this->assertAuthenticatedAs($a);
    auth()->logout();

    foreach (['a' => $a, 'b' => $b] as $tenant => $user) {
        $resolver->selected = $tenant;
        $tenants->run($tenant, fn () => jwtOn());
        $token = jwtToken(['email' => $user->email, 'jti' => 'same']);
        $this->get(route('escalated.sso.jwt.callback', ['jwt' => $token]))->assertRedirect();
        $this->assertAuthenticatedAs($user);
        auth()->logout();
        $this->get(route('escalated.sso.jwt.callback', ['jwt' => $token]))->assertForbidden();
    }
});

it('works with a sign-in link the host made itself', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    Route::middleware('web')->get('/host-login', fn (SsoService $sso) => redirect()->away($sso->samlLoginUrl()));
    parse_str((string) parse_url(ssoCookies($this, $this->get('/host-login'))->headers->get('Location'), PHP_URL_QUERY), $query);
    preg_match('/ID="([^"]+)"/', gzinflate(base64_decode($query['SAMLRequest'])), $m);

    ssoComplete($this, samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => $m[1]])))->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('returns each tab to the page it asked for', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $links = [];
    foreach (['one', 'two'] as $page) {
        $this->withSession(['url.intended' => 'http://localhost/'.$page]);
        $links[$page] = samlLink($this, $idp);
    }

    $this->get($links['one'])->assertRedirect('http://localhost/one');
    expect(session('url.intended'))->toBe('http://localhost/two');
    $this->get($links['two'])->assertRedirect('http://localhost/two');
});

it('sends no session cookie with a refused link, also to a browser that has one', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $link = samlLink($this, $idp);
    $browser = $this->withCookie(config('session.cookie'), session()->getId());

    $names = fn ($response) => array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
    expect($names($browser->get($link)->assertRedirect()))->toContain(config('session.cookie'))
        ->and($names($browser->get($link)->assertForbidden()))->not->toContain(config('session.cookie'))
        ->and($names(samlPost($browser, 'x')->assertForbidden()))->not->toContain(config('session.cookie'));
});

it('does not keep the link in the session', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();

    $this->get(samlLink($this, $idp))->assertRedirect();

    expect(json_encode(session()->all()))->not->toContain('token=');
});

it('refuses a state again for as long as the cookie could be sent', function () {
    $handoff = app(SsoHandoff::class);
    $identity = ['email' => 'person@example.com', 'name' => '', 'role' => ''];
    $browser = ssoStarted('jwt', 'state');
    $handoff->open($browser, 'jwt', $handoff->seal('jwt', 'state', $identity));

    $row = Escalated::db()->table(Escalated::table('sso_message_ids'))->where('kind', 'handoff')->sole();
    expect((int) $row->expires_at)->toBeGreaterThan(time() + SsoService::SAML_REQUEST_TTL)
        ->and(fn () => $handoff->open($browser, 'jwt', $handoff->seal('jwt', 'state', $identity)))->toThrow(SsoException::class, 'already used');
});

it('keeps at most five started sign-ins, each in a small cookie', function () {
    samlOn(new SamlIdp);
    $this->withSession(['url.intended' => 'http://localhost/'.str_repeat('x', 5000)]);
    foreach (range(1, 8) as $i) {
        samlStart($this);
    }

    $cookies = (fn () => $this->defaultCookies)->call($this);
    expect($cookies)->toHaveCount(5)
        ->and(max(array_map('strlen', $cookies)))->toBeLessThan(200);
});

it('reads the request in the assertion whatever prefixes the document uses', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $xml = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => samlStart($this)]);
    $xml = preg_replace('/<samlp:Response /', '<samlp:Response xmlns:a="urn:x" xmlns:p="urn:y" ', $xml, 1);

    ssoComplete($this, samlPost($this, $xml))->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('refuses when only another confirmation of the assertion names the request', function (string $method) {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $id = samlStart($this);

    samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), [
        'in_response_to' => $id, 'assertion_names_request' => false,
        'extra_confirmation' => '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:'.$method.'"><saml:SubjectConfirmationData NotOnOrAfter="2020-01-01T00:00:00Z" InResponseTo="'.$id.'"/></saml:SubjectConfirmation>',
    ]))->assertForbidden();
    $this->assertGuest();
})->with(['bearer', 'sender-vouches']);

it('sends no session cookie when the provider has been switched off', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $link = samlLink($this, $idp);
    $names = fn ($response) => array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());

    EscalatedSettings::set('sso_provider', 'none');
    expect($names($this->get($link)->assertNotFound()))->toBe([]);
    config(['escalated.access.sso' => false]);
    expect($names($this->get($link)->assertNotFound()))->toBe([])
        ->and(json_encode(session()->all()))->not->toContain('token=');
});

it('returns each tab to its page, also with long addresses', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $links = $pages = [];
    foreach (['one', 'two'] as $page) {
        $pages[$page] = 'http://localhost/'.$page.'?q='.str_repeat('x', 1000);
        $this->withSession(['url.intended' => $pages[$page]]);
        $links[$page] = samlLink($this, $idp);
    }

    $this->get($links['one'])->assertRedirect($pages['one']);
    $this->get($links['two'])->assertRedirect($pages['two']);
});

it('does not take the page of another tab when the cache has lost its own', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $this->withSession(['url.intended' => 'http://localhost/one?q='.str_repeat('x', 1000)]);
    $link = samlLink($this, $idp);
    $this->withSession(['url.intended' => $other = 'http://localhost/two']);
    Cache::flush();

    expect($this->get($link)->assertRedirect()->headers->get('Location'))->not->toContain('/one')->not->toContain('/two')
        ->and(session('url.intended'))->toBe($other);
});

it('carries nothing over from another account signed in to the browser', function (bool $same) {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $other = TestUser::forceCreate(['name' => 'Other', 'email' => 'other@example.com', 'password' => bcrypt('x')]);
    $link = samlLink($this, $idp);
    $this->actingAs($same ? $user : $other)->withSession(['auth.password_confirmed_at' => time()]);

    $this->get($link)->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(session()->has('auth.password_confirmed_at'))->toBe($same);
})->with(['the same account' => true, 'another account' => false]);

it('keeps no password confirmation from an account of another guard', function () {
    config(['auth.guards.other' => ['driver' => 'session', 'provider' => config('auth.guards.web.provider')]]);
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $link = samlLink($this, $idp);
    $other = ssoUser('other@example.com');
    $this->withSession([auth('other')->getName() => $other->id, 'auth.password_confirmed_at' => time()]);

    $this->get($link)->assertRedirect();

    $this->assertAuthenticatedAs($user, 'web');
    expect(session()->has('auth.password_confirmed_at'))->toBeFalse()
        ->and(session(auth('other')->getName()))->toBe($other->id);
});

it('signs in without the cache', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    $this->withSession(['url.intended' => $page = 'http://localhost/one?q='.str_repeat('x', 1000)]);
    Cache::shouldReceive('put', 'pull')->andThrow(new RuntimeException('cache down'));

    $this->get(samlLink($this, $idp))->assertRedirect($page);
    $this->assertAuthenticatedAs($user);
});

it('leaves a very long destination to the session', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $page = 'http://localhost/support/agent/tickets?search='.str_repeat('x', 9000);
    $this->withSession(['url.intended' => $page]);

    $this->get(samlLink($this, $idp))->assertRedirect($page);
});

it('keeps the link short whatever the provider sends', function () {
    $link = app(SsoHandoff::class)->seal('saml', '_'.str_repeat('a', 40), [
        'email' => str_repeat('a', 64).'@example.com', 'name' => str_repeat('é', 5000), 'role' => str_repeat('admins,', 5000),
    ]);

    expect(strlen($link))->toBeLessThan(2500);
});

it('ignores a request named outside the assertion', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $id = samlStart($this);
    $xml = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => $id, 'assertion_names_request' => false]);
    $xml = str_replace('</samlp:Status>', '<samlp:StatusDetail><saml:SubjectConfirmationData InResponseTo="'.$id.'"/></samlp:StatusDetail></samlp:Status>', $xml, $count);
    expect($count)->toBe(1);

    samlPost($this, $xml)->assertForbidden();
    $this->assertGuest();
});

it('refuses an assertion that does not name the request unless the whole response is signed', function (bool $signed) {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $id = samlStart($this);

    $response = samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), [
        'in_response_to' => $id, 'assertion_names_request' => false, 'sign_response' => $signed,
    ]));

    $signed ? ssoComplete($this, $response)->assertRedirect() : $response->assertForbidden();
    expect(auth()->check())->toBe($signed);
})->with(['response signed' => true, 'only the assertion signed' => false]);

it('opens the last step from a page of this site when session cookies are Strict', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    config(['session.same_site' => 'strict']);

    $page = samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => samlStart($this)]))
        ->assertOk()->getContent();
    expect(preg_match('/content="0;url=([^"]+)"/', $page, $m))->toBe(1);

    $this->get(html_entity_decode($m[1]))->assertRedirect(route('escalated.agent.dashboard'));
    $this->assertAuthenticatedAs($user);
});

it('answers 403 to parameters that are lists', function (string $provider, string $method, string $route, string $key) {
    $provider === 'saml' ? samlOn(new SamlIdp) : jwtOn();

    $this->{$method}(route($route).'?'.$key.'[]=x')->assertForbidden();
})->with([
    ['saml', 'get', 'escalated.sso.complete', 'token'],
    ['saml', 'post', 'escalated.sso.saml.acs', 'SAMLResponse'],
    ['jwt', 'get', 'escalated.sso.jwt.callback', 'jwt'],
]);

it('opens the page the user first asked for', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $this->withSession(['url.intended' => 'http://localhost/support/agent/tickets']);

    $this->get(samlLink($this, $idp))->assertRedirect('http://localhost/support/agent/tickets');
});

it('publishes SP metadata', function () {
    samlOn(new SamlIdp);

    $this->get(route('escalated.sso.saml.metadata'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/samlmetadata+xml')
        ->assertSee(route('escalated.sso.saml.acs'), false);
});

it('refuses SAML responses that fail any check', function (array $options) {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $id = samlStart($this);
    $tamper = $options['tamper'] ?? false;
    unset($options['tamper']);
    if (($options['signing_key'] ?? null) === 'other') {
        $options['signing_key'] = SamlIdp::keyPair()[0];
    }
    if (! array_key_exists('in_response_to', $options)) {
        $options['in_response_to'] = $id;
    } elseif ($options['in_response_to'] === 'unsolicited') {
        $options['in_response_to'] = null;
    }

    $xml = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), $options);
    if ($tamper) {
        $xml = str_replace('person@example.com', 'boss@example.com', $xml);
    }

    samlPost($this, $xml)->assertForbidden();

    $this->assertGuest();
})->with([
    'unsigned assertion' => [['sign_assertion' => false]],
    'only the Response signed' => [['sign_assertion' => false, 'sign_response' => true]],
    'signed by another key' => [['signing_key' => 'other']],
    'tampered after signing' => [['tamper' => true]],
    'wrong issuer' => [['issuer' => 'https://evil.example.test']],
    'wrong audience' => [['audience' => 'https://other-sp.example.test']],
    'wrong destination' => [['destination' => 'https://other-sp.example.test/acs']],
    'wrong recipient' => [['recipient' => 'https://other-sp.example.test/acs']],
    'expired' => [['not_before' => time() - 3600, 'not_on_or_after' => time() - 1800]],
    'unknown InResponseTo' => [['in_response_to' => '_never-issued']],
    'unsolicited' => [['in_response_to' => 'unsolicited']],
]);

it('refuses every SAML response while no certificate is configured', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    EscalatedSettings::set('sso_certificate', '');
    ssoUser();

    $this->get(route('escalated.sso.login'))->assertForbidden();
    samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata')))->assertForbidden();
    $this->assertGuest();
});

it('refuses a SAML assertion the second time', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    config(['escalated.sso.allow_idp_initiated' => true]);
    $xml = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'));

    samlPost($this, $xml)->assertRedirect();
    auth()->logout();

    samlPost($this, $xml)->assertForbidden();
    $this->assertGuest();
});

it('accepts an IdP-initiated response only when allowed', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    $user = ssoUser();
    config(['escalated.sso.allow_idp_initiated' => true]);

    samlPost($this, $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata')))->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('does not take an answer to a request for an IdP-initiated one', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    config(['escalated.sso.allow_idp_initiated' => true]);
    $xml = $idp->response(route('escalated.sso.saml.acs'), route('escalated.sso.saml.metadata'), ['in_response_to' => samlStart($this)]);
    // The outer Response is not signed; the assertion still names the request.
    $stripped = preg_replace('/(<samlp:Response[^>]*) InResponseTo="[^"]+"/', '$1', $xml, 1, $count);
    expect($count)->toBe(1);

    samlPost($this, $stripped)->assertForbidden();
    $this->assertGuest();
});

it('refuses a SAML request ID the second time', function () {
    $idp = new SamlIdp;
    samlOn($idp);
    ssoUser();
    $id = samlStart($this);
    $acs = route('escalated.sso.saml.acs');
    $aud = route('escalated.sso.saml.metadata');

    samlPost($this, $idp->response($acs, $aud, ['in_response_to' => $id]))->assertRedirect();
    auth()->logout();

    samlPost($this, $idp->response($acs, $aud, ['in_response_to' => $id]))->assertForbidden();
});

// --- OAuth ---------------------------------------------------------------------

function oauthOn(array $responses, array &$history): void
{
    ssoOn('oauth', [
        'sso_oauth_authorize_url' => 'https://idp.example.test/authorize',
        'sso_oauth_token_url' => 'https://idp.example.test/token',
        'sso_oauth_userinfo_url' => 'https://idp.example.test/userinfo',
        'sso_oauth_client_id' => 'client-id',
        'sso_oauth_client_secret' => 'client-secret',
    ]);

    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    app()->instance('escalated.sso.http_client', new Client(['handler' => $stack]));
}

function oauthReplies(string $email = 'person@example.com'): array
{
    return [
        new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'at-123', 'token_type' => 'Bearer', 'expires_in' => 3600])),
        new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['email' => $email, 'name' => 'Person', 'email_verified' => true])),
    ];
}

it('signs in through OAuth with state and PKCE', function () {
    $history = [];
    oauthOn(oauthReplies(), $history);
    $user = ssoUser();

    $location = $this->get(route('escalated.sso.login'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($location)->toStartWith('https://idp.example.test/authorize?')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['state'])->not->toBe('');

    $this->get(route('escalated.sso.oauth.callback', ['code' => 'auth-code', 'state' => $query['state']]))
        ->assertRedirect(route('escalated.agent.dashboard'));

    $this->assertAuthenticatedAs($user);
    parse_str((string) $history[0]['request']->getBody(), $tokenRequest);
    expect($tokenRequest['code'])->toBe('auth-code')
        ->and($tokenRequest['code_verifier'])->not->toBe('')
        ->and(rtrim(strtr(base64_encode(hash('sha256', $tokenRequest['code_verifier'], true)), '+/', '-_'), '='))->toBe($query['code_challenge']);
});

it('refuses an OAuth callback with a missing or wrong state', function () {
    $history = [];
    oauthOn(oauthReplies(), $history);
    ssoUser();

    $this->get(route('escalated.sso.login'));
    $this->get(route('escalated.sso.oauth.callback', ['code' => 'auth-code', 'state' => 'forged']))->assertForbidden();
    $this->assertGuest();

    $this->get(route('escalated.sso.oauth.callback', ['code' => 'auth-code']))->assertForbidden();
    $this->assertGuest();
    expect($history)->toBe([]);
});

// --- JWT -----------------------------------------------------------------------

it('signs in with a valid JWT', function () {
    jwtOn();
    $user = ssoUser();

    $this->get(route('escalated.sso.login'))
        ->assertRedirect('https://idp.example.test/jwt?return_to='.urlencode(route('escalated.sso.jwt.callback')));

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken()]))->assertRedirect();

    $this->assertAuthenticatedAs($user);
});

it('ties a JWT sign-in to the browser that started it when state is required', function (string $method) {
    jwtOn();
    config(['escalated.sso.jwt_require_state' => true]);
    $user = ssoUser();
    $start = function (): string {
        parse_str((string) parse_url(ssoCookies($this, $this->get(route('escalated.sso.login')))->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['return_to'];
    };
    $return = fn (string $returnTo) => $method === 'get'
        ? $this->get($returnTo.'&jwt='.jwtToken())
        : $this->post($returnTo, ['jwt' => jwtToken()]);

    $returnTo = $start();
    expect($returnTo)->toStartWith(route('escalated.sso.jwt.callback').'?state=');
    ssoComplete($this, $return($returnTo))->assertRedirect(route('escalated.agent.dashboard'));
    $this->assertAuthenticatedAs($user);
    auth()->logout();

    // The same state again, another browser, and no state at all.
    ssoComplete($this, $return($returnTo))->assertForbidden();
    $returnTo = $start();
    ssoOtherBrowser($this);
    ssoComplete($this, $return($returnTo))->assertForbidden();
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken()]))->assertForbidden();
    $this->assertGuest();
})->with(['get', 'post']);

it('refuses JWTs that fail any check', function (string $token) {
    jwtOn();
    ssoUser();
    expect(substr_count($token, '.'))->toBe(2);

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => $token]))->assertForbidden();
    $this->assertGuest();
})->with([
    'bad signature' => fn () => jwtToken([], 'another-secret-that-is-also-long-enough-0123456789'),
    'alg none' => fn () => rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=').'.'
        .rtrim(strtr(base64_encode(json_encode(['email' => 'person@example.com', 'aud' => 'http://localhost', 'exp' => time() + 60, 'jti' => 'x'])), '+/', '-_'), '=').'.',
    'other algorithm' => fn () => jwtToken([], SSO_JWT_SECRET.SSO_JWT_SECRET, 'HS512'),
    'no exp' => fn () => JWT::encode(['email' => 'person@example.com', 'aud' => 'http://localhost', 'jti' => 'x1'], SSO_JWT_SECRET, 'HS256'),
    'expired' => fn () => jwtToken(['exp' => time() - 3600, 'iat' => time() - 7200]),
    'wrong audience' => fn () => jwtToken(['aud' => 'https://elsewhere.example.test']),
    'no jti' => fn () => JWT::encode(['email' => 'person@example.com', 'aud' => 'http://localhost', 'exp' => time() + 60], SSO_JWT_SECRET, 'HS256'),
]);

it('refuses an email the provider does not call verified', function (mixed $verified, bool $accepted) {
    $user = ssoUser();

    jwtOn();
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email_verified' => $verified])]))->assertStatus($accepted ? 302 : 403);
    $accepted ? $this->assertAuthenticatedAs($user) : $this->assertGuest();
    auth()->logout();

    $history = [];
    $replies = oauthReplies();
    $replies[1] = new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['email' => $user->email, 'email_verified' => $verified]));
    oauthOn($replies, $history);
    parse_str((string) parse_url($this->get(route('escalated.sso.login'))->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->get(route('escalated.sso.oauth.callback', ['code' => 'auth-code', 'state' => $query['state']]))->assertStatus($accepted ? 302 : 403);
    $accepted ? $this->assertAuthenticatedAs($user) : $this->assertGuest();
})->with([[false, false], ['False', false], [null, false], [[], false], [true, true], ['true', true], [1, true]]);

it('refuses a JWT the second time', function () {
    jwtOn();
    ssoUser();
    $token = jwtToken();

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => $token]))->assertRedirect();
    auth()->logout();

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => $token]))->assertForbidden();
    $this->assertGuest();
});

// --- Provisioning and role mapping --------------------------------------------

it('refuses an unknown email unless user creation is on', function () {
    jwtOn();

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email' => 'new@example.com'])]))->assertForbidden();
    $this->assertGuest();

    config(['escalated.sso.create_users' => true]);
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email' => 'new@example.com', 'name' => 'New Person'])]))
        ->assertRedirect();

    $created = TestUser::where('email', 'new@example.com')->first();
    expect($created)->not->toBeNull()
        ->and($created->name)->toBe('New Person');
    $this->assertAuthenticatedAs($created);
});

it('keeps message IDs apart when a tenant or an ID contains a separator', function () {
    config(['escalated.tenancy.enabled' => true]);
    app()->instance(TenantResolver::class, new TestTenantResolver);
    $claim = fn (string $tenant, string $id) => app(TenantContext::class)->run($tenant, fn () => app(SsoMessageIds::class)->claim('jwt', $id, time() + 60));

    expect($claim('a|b', 'c'))->toBeTrue()
        ->and($claim('a', 'b|c'))->toBeTrue()
        ->and($claim('a', 'b|c'))->toBeFalse();
});

it('creates a user in tenant mode only when the host gives it access', function () {
    $elsewhere = ssoUser('elsewhere@example.com');
    $resolver = new TestTenantResolver;
    $resolver->selected = 'a';
    $resolver->members = ['a' => [], 'b' => [$elsewhere->id]];
    app()->instance(TenantResolver::class, $resolver);
    config(['escalated.tenancy.enabled' => true, 'escalated.sso.create_users' => true]);
    app(TenantContext::class)->run('a', fn () => jwtOn());
    $signIn = fn (string $email) => $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email' => $email])]));

    $signIn('elsewhere@example.com')->assertForbidden();
    $signIn('new@example.com')->assertForbidden();
    $this->assertGuest();
    expect(TestUser::where('email', 'new@example.com')->exists())->toBeFalse();

    TestUser::created(function (TestUser $user) use ($resolver) {
        $resolver->members['a'][] = $user->id;
    });
    $signIn('new@example.com')->assertRedirect();
    $this->assertAuthenticatedAs(TestUser::where('email', 'new@example.com')->sole());
});

it('refuses an existing user whose access to the tenant ended', function () {
    $user = ssoUser();
    $resolver = new class extends TestTenantResolver
    {
        public bool $active = false;

        public function canAccess(Model $user, string $tenantId): bool
        {
            return $this->active && parent::canAccess($user, $tenantId);
        }
    };
    $resolver->selected = 'a';
    $resolver->members = ['a' => [$user->id]];
    app()->instance(TenantResolver::class, $resolver);
    config(['escalated.tenancy.enabled' => true]);
    app(TenantContext::class)->run('a', fn () => jwtOn());
    $signIn = fn () => $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email' => $user->email])]));

    $signIn()->assertForbidden();
    $this->assertGuest();

    $resolver->active = true;
    $signIn()->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('maps the role claim only with roles on and role sync on', function () {
    (new PermissionSeeder)->run();
    jwtOn();
    $user = ssoUser();

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['role' => 'light_agent'])]));
    expect(CheckPermission::userPermissions($user->getKey()))->toBe([]);

    auth()->logout();
    config(['escalated.access.roles_permissions' => true, 'escalated.sso.sync_roles' => true]);
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['role' => 'light_agent'])]));
    expect(CheckPermission::userPermissions($user->getKey()))->toContain('reply.create_internal')
        ->not->toContain('ticket.assign');

    auth()->logout();
    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['role' => 'no-such-role'])]));
    expect(CheckPermission::userPermissions($user->getKey()))->toContain('reply.create_internal');
});

it('refuses an email that matches more than one user', function () {
    jwtOn();
    ssoUser('person@example.com');
    ssoUser('Person@Example.com');

    $this->get(route('escalated.sso.jwt.callback', ['jwt' => jwtToken(['email' => 'person@example.com'])]))->assertForbidden();
    $this->assertGuest();
})->skip(fn () => in_array(TestDatabase::driver(), ['mysql', 'mariadb'], true), 'the users table does not allow both addresses on this driver');

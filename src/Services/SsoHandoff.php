<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Finishes a sign-in only in the browser that started it.
 *
 * An identity provider answers with a cross-site POST, which carries no
 * SameSite=Lax cookie. So the callback checks the answer and seals the identity
 * into a link, and the page behind that link, a GET with the cookies, signs in
 * only if this browser started the request the answer is for.
 *
 * Each started sign-in has a cookie of its own. Tabs that start or finish at
 * the same moment would overwrite each other's changes to the session.
 */
class SsoHandoff
{
    /** Seconds the sealed link works. */
    public const LINK_TTL = 120;

    public const COOKIE_PREFIX = 'escalated_sso_';

    /** Sign-ins one browser may have open. */
    protected const MAX_PENDING = 5;

    /**
     * A longer destination goes to the cache. Encrypted, all cookies together
     * have to fit in the headers a web server accepts.
     */
    protected const MAX_DESTINATION = 250;

    /** Longer than any URL a web server accepts: left to the session. */
    protected const MAX_CACHED = 8192;

    public function __construct(
        protected TenantContext $tenants,
        protected SsoMessageIds $messageIds,
    ) {}

    /** Note that this browser started the request with this ID. */
    public function start(Request $request, string $provider, string $id): void
    {
        $pending = $this->pending($request);
        asort($pending);
        foreach (array_slice(array_keys($pending), 0, max(0, count($pending) - self::MAX_PENDING + 1)) as $oldest) {
            Cookie::queue(Cookie::forget($oldest));
        }

        $lifetime = SsoService::SAML_REQUEST_TTL + self::LINK_TTL;
        $destination = $request->hasSession() ? (string) $request->session()->get('url.intended', '') : '';

        $cookie = $this->cookie($this->purpose($provider), $id);
        if (strlen($destination) > self::MAX_DESTINATION && strlen($destination) <= self::MAX_CACHED) {
            // The sign-in works without it.
            rescue(fn () => Cache::put($this->cacheKey($cookie), $destination, $lifetime));
        }

        Cookie::queue(Cookie::make($cookie, json_encode([
            'expires' => time() + $lifetime,
            // Each tab goes back to the page it asked for.
            'destination' => strlen($destination) <= self::MAX_DESTINATION ? $destination : null,
            'fingerprint' => strlen($destination) <= self::MAX_DESTINATION ? null : hash('sha256', $destination),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), intdiv($lifetime, 60)));
    }

    /** @param  array{email: string, name: string, role: string}  $identity */
    public function seal(string $provider, string $id, array $identity): string
    {
        // The link has to fit in a URL. A role this long names none of ours.
        $identity['name'] = mb_substr($identity['name'], 0, 255);
        $identity['role'] = strlen($identity['role']) <= 255 ? $identity['role'] : '';

        return Crypt::encryptString(json_encode([
            'for' => $this->purpose($provider),
            'id' => $id,
            'expires' => time() + self::LINK_TTL,
            'identity' => $identity,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The identity in a sealed link and the page to go to ('' for the
     * dashboard), once, in the browser that started the sign-in.
     *
     * @return array{identity: array{email: string, name: string, role: string}, destination: string}
     *
     * @throws SsoException
     */
    public function open(Request $request, string $provider, string $sealed): array
    {
        try {
            $data = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new SsoException('SSO refused: the sign-in link is not valid.', 0, $e);
        }

        if (! is_array($data) || ($data['for'] ?? null) !== $this->purpose($provider) || (int) ($data['expires'] ?? 0) < time()) {
            throw new SsoException('SSO refused: the sign-in link has expired or is for something else.');
        }

        $cookie = $this->cookie($data['for'], (string) $data['id']);
        $started = $this->read($request, $cookie);
        if ($started === null) {
            throw new SsoException('SSO refused: this browser did not start the sign-in.');
        }
        Cookie::queue(Cookie::forget($cookie));

        // Two requests can carry the same cookie, so it does not make this
        // single-use. Kept for as long as the cookie could still be sent.
        if (! $this->messageIds->claim('handoff', hash('sha256', $data['for'].'|'.$data['id']), $started['expires'] + 1)) {
            throw new SsoException('SSO refused: the sign-in link was already used.');
        }

        return ['identity' => $data['identity'], 'destination' => $started['destination'] ?? $this->longDestination($request, $cookie, $started['fingerprint'])];
    }

    /** @return array<string, int> Expiry of each started sign-in, by cookie name. */
    protected function pending(Request $request): array
    {
        $pending = [];
        foreach ($request->cookies->keys() as $name) {
            if (Str::startsWith((string) $name, self::COOKIE_PREFIX)) {
                $pending[$name] = $this->read($request, $name)['expires'] ?? 0;
            }
        }

        return $pending;
    }

    /** @return array{expires: int, destination: string|null, fingerprint: string}|null */
    protected function read(Request $request, string $cookie): ?array
    {
        $value = $request->cookies->get($cookie);
        $started = is_string($value) ? json_decode($value, true) : null;

        if (! is_array($started) || (int) ($started['expires'] ?? 0) < time()) {
            return null;
        }

        return [
            'expires' => (int) $started['expires'],
            'destination' => isset($started['destination']) ? (string) $started['destination'] : null,
            'fingerprint' => (string) ($started['fingerprint'] ?? ''),
        ];
    }

    /** Named after the request, so it only answers for the same provider and tenant. */
    protected function cookie(string $purpose, string $id): string
    {
        return self::COOKIE_PREFIX.substr(hash('sha256', $purpose.'|'.$id), 0, 32);
    }

    /** From the cache or else the session, which may meanwhile note the page of another tab. */
    protected function longDestination(Request $request, string $cookie, string $fingerprint): string
    {
        $noted = $request->hasSession() ? $request->session()->get('url.intended') : null;
        foreach ([rescue(fn () => Cache::pull($this->cacheKey($cookie))), $noted] as $destination) {
            if (is_string($destination) && hash_equals($fingerprint, hash('sha256', $destination))) {
                return $destination;
            }
        }

        return '';
    }

    protected function cacheKey(string $cookie): string
    {
        return 'escalated:sso:destination:'.$cookie;
    }

    /** A link of another provider, tenant or feature does not work here. */
    protected function purpose(string $provider): string
    {
        return "escalated.sso.{$provider}|".($this->tenants->enabled() ? $this->tenants->id() : '');
    }
}

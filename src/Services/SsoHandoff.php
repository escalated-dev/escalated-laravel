<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;

/**
 * Finishes a sign-in only in the browser that started it.
 *
 * An identity provider answers with a cross-site POST, which carries no
 * SameSite=Lax session cookie. So the callback checks the answer and seals the
 * identity into a link, and the page behind that link, a GET with the session,
 * signs in only if this session started the request the answer is for.
 */
class SsoHandoff
{
    /** Seconds the sealed link works. */
    public const LINK_TTL = 120;

    protected const PENDING = 'escalated.sso.pending';

    /** Sign-ins one session may have open, for people with several tabs. */
    protected const MAX_PENDING = 5;

    public function __construct(
        protected TenantContext $tenants,
        protected SsoMessageIds $messageIds,
    ) {}

    /** Note that this session started the request with this ID. */
    public function start(Session $session, string $provider, string $id): void
    {
        $pending = $this->pending($session);
        $pending[$id] = array_filter([
            'for' => $this->purpose($provider),
            'expires' => time() + SsoService::SAML_REQUEST_TTL + self::LINK_TTL,
            // Each tab goes back to the page it asked for.
            'intended' => $session->get('url.intended'),
        ]);

        $session->put(self::PENDING, array_slice($pending, -self::MAX_PENDING, preserve_keys: true));
    }

    /** @param  array{email: string, name: string, role: string}  $identity */
    public function seal(string $provider, string $id, array $identity): string
    {
        return Crypt::encryptString(json_encode([
            'for' => $this->purpose($provider),
            'id' => $id,
            'expires' => time() + self::LINK_TTL,
            'identity' => $identity,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The identity in a sealed link, once, in the session that started it.
     *
     * @return array{email: string, name: string, role: string}
     *
     * @throws SsoException
     */
    public function open(Session $session, string $provider, string $sealed): array
    {
        try {
            $data = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new SsoException('SSO refused: the sign-in link is not valid.', 0, $e);
        }

        if (! is_array($data) || ($data['for'] ?? null) !== $this->purpose($provider) || (int) ($data['expires'] ?? 0) < time()) {
            throw new SsoException('SSO refused: the sign-in link has expired or is for something else.');
        }

        $id = (string) $data['id'];
        $pending = $this->pending($session);
        $started = $pending[$id] ?? null;
        if ($started === null || $started['for'] !== $data['for']) {
            throw new SsoException('SSO refused: this browser did not start the sign-in.');
        }
        unset($pending[$id]);
        $session->put(self::PENDING, $pending);

        // Requests of one session can run at the same time, so the session
        // alone does not make this single-use. Kept as long as the session
        // could still name the request.
        if (! $this->messageIds->claim('handoff', hash('sha256', $data['for'].'|'.$id), (int) $started['expires'] + 1)) {
            throw new SsoException('SSO refused: the sign-in link was already used.');
        }

        isset($started['intended']) ? $session->put('url.intended', $started['intended']) : $session->forget('url.intended');

        return $data['identity'];
    }

    /** @return array<string, array{for: string, expires: int, intended?: string}> */
    protected function pending(Session $session): array
    {
        return array_filter((array) $session->get(self::PENDING, []), fn ($entry) => is_array($entry) && $entry['expires'] >= time());
    }

    /** A link of another provider, tenant or feature does not work here. */
    protected function purpose(string $provider): string
    {
        return "escalated.sso.{$provider}|".($this->tenants->enabled() ? $this->tenants->id() : '');
    }
}

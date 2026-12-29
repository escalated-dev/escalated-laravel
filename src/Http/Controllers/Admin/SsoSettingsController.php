<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Http\Controllers\Concerns\KeepsSecretsOutOfSession;
use Escalated\Laravel\Services\SsoService;
use Escalated\Laravel\Support\SecretMask;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

class SsoSettingsController extends Controller
{
    use KeepsSecretsOutOfSession;

    /** Stored secrets the page sees only as a mask. */
    protected const SECRET_KEYS = ['sso_jwt_secret', 'sso_oauth_client_secret'];

    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(SsoService $sso): mixed
    {
        $settings = $sso->getConfig();

        foreach (self::SECRET_KEYS as $key) {
            $settings[$key] = SecretMask::mask($settings[$key] ?? null);
        }

        return $this->renderer->render('Escalated/Admin/Settings/SsoSettings', [
            'settings' => $settings,
            'samlAvailable' => $sso->samlAvailable(),
            // What the admin gives the identity provider.
            'endpoints' => $sso->endpoints(),
        ]);
    }

    public function update(Request $request, SsoService $sso)
    {
        return $this->withoutKeeping(self::SECRET_KEYS, $request, fn () => $this->save($request, $sso));
    }

    protected function save(Request $request, SsoService $sso): RedirectResponse
    {
        if ($request->input('sso_provider') === 'saml' && ! $sso->samlAvailable()) {
            // Older settings pages only render validation errors inside the SAML section.
            throw ValidationException::withMessages([
                'sso_provider' => SsoService::SAML_INSTALL,
                'sso_entity_id' => SsoService::SAML_INSTALL,
            ]);
        }

        $validated = $request->validate([
            'sso_provider' => ['required', 'string', 'in:none,saml,jwt,oauth'],
            'sso_entity_id' => ['nullable', 'string', 'max:500'],
            'sso_url' => ['nullable', 'url', 'max:500'],
            'sso_login_url' => ['nullable', 'url', 'max:500'],
            'sso_logout_url' => ['nullable', 'url', 'max:500'],
            'sso_metadata_url' => ['nullable', 'url', 'max:500'],
            'sso_certificate' => ['nullable', 'string', 'max:10000'],
            'sso_attr_email' => ['nullable', 'string', 'max:100'],
            'sso_attr_name' => ['nullable', 'string', 'max:100'],
            'sso_attr_role' => ['nullable', 'string', 'max:100'],
            'sso_jwt_secret' => ['nullable', 'string', 'max:500'],
            'sso_jwt_algorithm' => ['nullable', 'string', 'in:HS256,HS384,HS512,RS256,RS384,RS512'],
            'sso_oauth_authorize_url' => ['nullable', 'url', 'max:500'],
            'sso_oauth_token_url' => ['nullable', 'url', 'max:500'],
            'sso_oauth_userinfo_url' => ['nullable', 'url', 'max:500'],
            'sso_oauth_client_id' => ['nullable', 'string', 'max:255'],
            'sso_oauth_client_secret' => ['nullable', 'string', 'max:500'],
            'sso_oauth_scopes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['sso_provider'] === 'saml') {
            $request->validate([
                'sso_entity_id' => ['required', 'string', 'max:500'],
                'sso_login_url' => ['required', 'url', 'max:500'],
            ]);
        }

        if ($validated['sso_provider'] === 'jwt') {
            $request->validate([
                'sso_url' => ['required', 'url', 'max:500'],
                'sso_jwt_secret' => ['required', 'string', 'max:500'],
            ]);
        }

        if ($validated['sso_provider'] === 'oauth') {
            $request->validate([
                'sso_oauth_authorize_url' => ['required', 'url', 'max:500'],
                'sso_oauth_token_url' => ['required', 'url', 'max:500'],
                'sso_oauth_userinfo_url' => ['required', 'url', 'max:500'],
                'sso_oauth_client_id' => ['required', 'string', 'max:255'],
            ]);
        }

        // The page posts the mask back for a secret the admin did not change.
        foreach (self::SECRET_KEYS as $key) {
            if (SecretMask::isMasked($validated[$key] ?? null)) {
                unset($validated[$key]);
            }
        }

        $sso->saveConfig($validated);

        return redirect()->back()->with('success', 'SSO settings updated.');
    }
}

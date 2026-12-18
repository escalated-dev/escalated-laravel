<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Services\SsoService;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    // The SSO screens exist only while SSO is switched on.
    config(['escalated.access.sso' => true]);
});

it('shows the sso settings page', function () {
    $admin = $this->createAdmin();

    $this->actingAs($admin)
        ->get(route('escalated.admin.settings.sso'))
        ->assertOk();
});

it('explains an unavailable SAML provider without changing saved settings', function () {
    EscalatedSettings::set('sso_provider', 'jwt');
    EscalatedSettings::set('sso_jwt_secret', 'keep-this-secret');
    $this->partialMock(SsoService::class)->shouldReceive('samlAvailable')->andReturn(false);
    $this->actingAs($this->createAdmin());

    $this->get(route('escalated.admin.settings.sso'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('samlAvailable', false)
            ->where('settings.sso_jwt_secret', '********'));

    $this->postJson(route('escalated.admin.settings.sso.update'), [
        'sso_provider' => 'saml',
        'sso_login_url' => 'https://id.example.com/login',
        'sso_entity_id' => 'new-id',
        'sso_jwt_secret' => 'changed',
    ])->assertUnprocessable()->assertJsonValidationErrors('sso_provider')
        ->assertJsonPath('errors.sso_provider.0', fn ($message) => str_contains($message, 'composer require "onelogin/php-saml:^4.3"'));

    expect(EscalatedSettings::get('sso_provider'))->toBe('jwt')
        ->and(EscalatedSettings::get('sso_jwt_secret'))->toBe('keep-this-secret')
        ->and(EscalatedSettings::get('sso_entity_id'))->not->toBe('new-id');
});

it('lets an admin leave unavailable SAML and keeps masked secrets', function (string $provider) {
    $this->partialMock(SsoService::class)->shouldReceive('samlAvailable')->andReturn(false);
    EscalatedSettings::set('sso_provider', 'saml');
    EscalatedSettings::set('sso_jwt_secret', 'keep-this-secret');
    $this->actingAs($this->createAdmin())->post(route('escalated.admin.settings.sso.update'), [
        'sso_provider' => $provider,
        'sso_jwt_secret' => '********',
        'sso_url' => 'https://id.example.com/login',
        'sso_oauth_authorize_url' => 'https://id.example.com/auth',
        'sso_oauth_token_url' => 'https://id.example.com/token',
        'sso_oauth_userinfo_url' => 'https://id.example.com/user',
        'sso_oauth_client_id' => 'client-id',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(EscalatedSettings::get('sso_provider'))->toBe($provider)
        ->and(EscalatedSettings::get('sso_jwt_secret'))->toBe('keep-this-secret');
})->with(['none', 'oauth', 'jwt']);

it('stores oauth configuration', function () {
    $admin = $this->createAdmin();

    $this->actingAs($admin)
        ->post(route('escalated.admin.settings.sso.update'), [
            'sso_provider' => 'oauth',
            'sso_oauth_authorize_url' => 'https://id.example.com/oauth/authorize',
            'sso_oauth_token_url' => 'https://id.example.com/oauth/token',
            'sso_oauth_userinfo_url' => 'https://id.example.com/oauth/userinfo',
            'sso_oauth_client_id' => 'client-id',
            'sso_oauth_client_secret' => 'client-secret',
            'sso_oauth_scopes' => 'openid profile email',
            'sso_attr_email' => 'email',
            'sso_attr_name' => 'name',
            'sso_attr_role' => 'role',
        ])
        ->assertRedirect();

    expect(EscalatedSettings::get('sso_provider'))->toBe('oauth');
    expect(EscalatedSettings::get('sso_oauth_token_url'))->toBe('https://id.example.com/oauth/token');
});

it('requires oauth endpoints and client id when oauth is enabled', function () {
    $admin = $this->createAdmin();

    $this->actingAs($admin)
        ->from(route('escalated.admin.settings.sso'))
        ->post(route('escalated.admin.settings.sso.update'), [
            'sso_provider' => 'oauth',
        ])
        ->assertSessionHasErrors([
            'sso_oauth_authorize_url',
            'sso_oauth_token_url',
            'sso_oauth_userinfo_url',
            'sso_oauth_client_id',
        ]);
});

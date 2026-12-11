<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Support\InboundEmailSettings;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

/*
 * The agent reply, reopen and quoted-history options on the admin
 * Settings page: stored in EscalatedSettings, config as the fallback.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent || (bool) $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    $this->admin = $this->createAdmin();
    config(['escalated.inbound_email.enabled' => true, 'escalated.email.inbound_secret' => 'test-secret']);
});

const AGENT_REPLY_SETTING_KEYS = [
    'agent_replies_enabled', 'agent_replies_require_authentication',
    'agent_replies_allowed_domains', 'agent_replies_notify_on_rejection',
    'agent_replies_trusted_authserv_ids',
];

const REPLY_HANDLING_SETTING_KEYS = ['reopen_on_requester_reply', 'reopen_on_agent_reply', 'strip_quoted_requester_replies'];

it('shows the options with config values until an admin saves them', function () {
    config([
        'escalated.inbound_email.agent_replies' => ['enabled' => true, 'allowed_domains' => ['Example.com', 'corp.example.net'], 'trusted_authserv_ids' => ['mx.example.com']],
        'escalated.inbound_email.reopen_on_reply' => ['requester' => 'resolved_only'],
    ]);

    $this->actingAs($this->admin)->get(route('escalated.admin.settings'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settings.agent_replies_enabled', true)
            ->where('settings.agent_replies_require_authentication', true)
            ->where('settings.agent_replies_allowed_domains', 'example.com, corp.example.net')
            ->where('settings.agent_replies_notify_on_rejection', true)
            ->where('settings.agent_replies_trusted_authserv_ids', 'mx.example.com')
            ->where('settings.reopen_on_requester_reply', 'resolved_only')
            ->where('settings.reopen_on_agent_reply', 'never')
            ->where('settings.strip_quoted_requester_replies', false)
            ->where('agent_replies_notice', null)
            ->where('supported_settings', fn ($keys) => collect([...AGENT_REPLY_SETTING_KEYS, ...REPLY_HANDLING_SETTING_KEYS])
                ->every(fn ($key) => collect($keys)->contains($key))));
});

it('saves the options, and the saved values win over config', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => false]);

    $this->actingAs($this->admin)->post(route('escalated.admin.settings.update'), [
        'agent_replies_enabled' => true,
        'agent_replies_require_authentication' => false,
        'agent_replies_allowed_domains' => " Example.com;\ncorp.example.net ",
        'agent_replies_notify_on_rejection' => false,
        'agent_replies_trusted_authserv_ids' => 'MX.Example.com,  mx2.example.com',
        'reopen_on_requester_reply' => 'never',
        'reopen_on_agent_reply' => 'resolved_only',
        'strip_quoted_requester_replies' => true,
    ])->assertSessionHasNoErrors();

    expect(EscalatedSettings::get('agent_replies_allowed_domains'))->toBe('example.com, corp.example.net')
        ->and(InboundEmailSettings::agentRepliesEnabled())->toBeTrue()
        ->and(InboundEmailSettings::agentRepliesRequireAuthentication())->toBeFalse()
        ->and(InboundEmailSettings::agentRepliesNotifyOnRejection())->toBeFalse()
        ->and(InboundEmailSettings::agentRepliesAllowedDomains())->toBe(['example.com', 'corp.example.net'])
        ->and(EscalatedSettings::get('agent_replies_trusted_authserv_ids'))->toBe('mx.example.com, mx2.example.com')
        ->and(InboundEmailSettings::trustedAuthservIds())->toBe(['mx.example.com', 'mx2.example.com'])
        ->and(InboundEmailSettings::reopenOnReply('requester'))->toBe('never')
        ->and(InboundEmailSettings::reopenOnReply('agent'))->toBe('resolved_only')
        ->and(InboundEmailSettings::stripQuotedRequesterReplies())->toBeTrue();
});

it('refuses an unknown reopen value or a malformed domain', function () {
    $this->actingAs($this->admin)->post(route('escalated.admin.settings.update'), [
        'reopen_on_agent_reply' => 'sometimes',
        'agent_replies_allowed_domains' => 'example.com, not a domain',
        'agent_replies_trusted_authserv_ids' => 'mx.example.com, mx/evil',
    ])->assertSessionHasErrors(['reopen_on_agent_reply', 'agent_replies_allowed_domains', 'agent_replies_trusted_authserv_ids']);

    expect(EscalatedSettings::get('reopen_on_agent_reply'))->toBeNull();
});

it('hides the agent reply switches and explains why when no inbound secret is set', function () {
    config(['escalated.email.inbound_secret' => '']);

    $this->actingAs($this->admin)->get(route('escalated.admin.settings'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('agent_replies_notice', fn ($notice) => str_contains((string) $notice, 'ESCALATED_EMAIL_INBOUND_SECRET'))
            ->where('supported_settings', fn ($keys) => collect(AGENT_REPLY_SETTING_KEYS)->every(fn ($key) => ! collect($keys)->contains($key))
                && collect(REPLY_HANDLING_SETTING_KEYS)->every(fn ($key) => collect($keys)->contains($key))));
});

it('hides every inbound option while inbound email is off in config', function () {
    config(['escalated.inbound_email.enabled' => false]);

    $this->actingAs($this->admin)->get(route('escalated.admin.settings'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('supported_settings', fn ($keys) => collect([...AGENT_REPLY_SETTING_KEYS, ...REPLY_HANDLING_SETTING_KEYS])
                ->every(fn ($key) => ! collect($keys)->contains($key))));
});

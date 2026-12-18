<?php

/*
 * The agent's "Connect an AI assistant" page and its token endpoints, and
 * Admin > Settings > MCP (docs/mcp.md).
 */

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/helpers.php';

const MCP_PAGE_URL = '/support/agent/ai-assistants';
const MCP_TOKENS_URL = '/support/agent/ai-assistants/tokens';

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    $this->agent = $this->createAgent();
});

function mcpSharedProps(mixed $user, string $url = '/support/agent/tickets'): array
{
    return test()->actingAs($user)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
        ->get($url)->assertOk()->json('props.escalated');
}

// --- Off (the default) -----------------------------------------------------------

it('answers 404 on every agent route while MCP is off', function () {
    $token = ApiToken::createToken($this->agent, 'MCP: Old', ['agent'], null, 'mcp')['token'];

    $this->actingAs($this->agent)->get(MCP_PAGE_URL)->assertNotFound();
    $this->actingAs($this->agent)->postJson(MCP_TOKENS_URL, ['name' => 'Laptop'])->assertNotFound();
    $this->actingAs($this->agent)->deleteJson(MCP_TOKENS_URL.'/'.$token->id)->assertNotFound();

    expect(ApiToken::where('kind', 'mcp')->count())->toBe(1);
});

it('shares no connect page link while MCP is off', function () {
    expect(mcpSharedProps($this->agent))->not->toHaveKey('mcp_connect_url');
});

// --- On ------------------------------------------------------------------------

it('shares the connect page link with agents only while MCP is on', function () {
    EscalatedSettings::set('mcp_enabled', '1');

    expect(mcpSharedProps($this->agent)['mcp_connect_url'])->toBe(url(MCP_PAGE_URL))
        ->and(mcpSharedProps($this->createTestUser(['email' => 'customer@example.com']), route('escalated.customer.tickets.index')))
        ->not->toHaveKey('mcp_connect_url');
});

it('renders the connect page with the endpoint, the agent\'s MCP tokens and what assistants may do', function () {
    EscalatedSettings::set('mcp_enabled', '1');
    $mine = ApiToken::createToken($this->agent, 'MCP: Laptop', ['agent'], null, 'mcp')['token'];
    ApiToken::createToken($this->agent, 'Admin-made', ['agent']);
    ApiToken::createToken($this->agent, 'Browser extension', ['agent'], null, 'browser_extension', str_repeat('a', 32));
    ApiToken::createToken($this->createAgent(['email' => 'b@example.com']), 'MCP: Theirs', ['agent'], null, 'mcp');

    $this->actingAs($this->agent)->get(MCP_PAGE_URL)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Escalated/Agent/ConnectAiAssistant', false)
            ->where('mcp_url', url(MCP_URL))
            ->where('create_url', url(MCP_TOKENS_URL))
            ->where('revoke_url_template', url(MCP_TOKENS_URL.'/__ID__'))
            ->where('settings', ['allow_customer_replies' => false, 'allow_ticket_updates' => true])
            ->has('tokens', 1)
            ->where('tokens.0.id', $mine->id)
            ->where('tokens.0.name', 'Laptop')
            ->where('tokens.0.last_used_at', null)
            ->missing('tokens.0.token')
        );
});

it('creates a token once: an agent MCP token, shown in the answer and never again', function () {
    EscalatedSettings::set('mcp_enabled', '1');

    $response = $this->actingAs($this->agent)->postJson(MCP_TOKENS_URL, ['name' => '  Claude Code on my laptop '])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('token.name', 'Claude Code on my laptop')
        ->assertJsonPath('mcp_url', url(MCP_URL));

    $plain = $response->json('plain_text_token');
    $token = ApiToken::findOrFail($response->json('token.id'));

    expect($plain)->toMatch('/^[0-9a-f]{64}$/')
        ->and($token->name)->toBe('MCP: Claude Code on my laptop')
        ->and($token->kind)->toBe('mcp')
        ->and($token->abilities)->toBe(['agent'])
        ->and($token->expires_at)->toBeNull()
        ->and($token->token)->toBe(hash('sha256', $plain))
        ->and((string) $token->tokenable_id)->toBe((string) $this->agent->id);

    // It works on the MCP endpoint as this agent.
    mcpRpc($plain, 'ping')->assertOk();

    // The page lists it without the secret.
    $this->actingAs($this->agent)->get(MCP_PAGE_URL)
        ->assertInertia(fn (AssertableInertia $page) => $page->has('tokens', 1)->missing('tokens.0.token')->missing('tokens.0.plain_text_token'));
});

it('needs a name for a new token', function (mixed $name) {
    EscalatedSettings::set('mcp_enabled', '1');

    $this->actingAs($this->agent)->postJson(MCP_TOKENS_URL, ['name' => $name])->assertUnprocessable();

    expect(ApiToken::count())->toBe(0);
})->with(['', '   ', [str_repeat('x', 65)], null]);

it('revokes the agent\'s own MCP token, and no other', function () {
    EscalatedSettings::set('mcp_enabled', '1');
    $mine = ApiToken::createToken($this->agent, 'MCP: Laptop', ['agent'], null, 'mcp')['token'];
    $theirs = ApiToken::createToken($this->createAgent(['email' => 'b@example.com']), 'MCP: Theirs', ['agent'], null, 'mcp')['token'];
    $notMcp = ApiToken::createToken($this->agent, 'Admin-made', ['agent'])['token'];

    $this->actingAs($this->agent)->deleteJson(MCP_TOKENS_URL.'/'.$theirs->id)->assertNotFound();
    $this->actingAs($this->agent)->deleteJson(MCP_TOKENS_URL.'/'.$notMcp->id)->assertNotFound();
    $this->actingAs($this->agent)->deleteJson(MCP_TOKENS_URL.'/'.$mine->id)->assertOk()->assertJsonPath('message', 'Token revoked.');

    expect(ApiToken::find($mine->id))->toBeNull()
        ->and(ApiToken::find($theirs->id))->not->toBeNull()
        ->and(ApiToken::find($notMcp->id))->not->toBeNull();
});

it('refuses the connect page to a user without agent access', function () {
    EscalatedSettings::set('mcp_enabled', '1');

    $this->actingAs($this->createTestUser())->get(MCP_PAGE_URL)->assertForbidden();
});

// --- Admin > Settings > MCP ------------------------------------------------------

it('shows the MCP settings with their defaults', function () {
    $this->actingAs($this->createAdmin())->get('/support/admin/settings/mcp')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Escalated/Admin/Settings/Mcp', false)
            ->where('settings', [
                'mcp_enabled' => false,
                'mcp_allow_customer_replies' => false,
                'mcp_allow_ticket_updates' => true,
            ])
            ->where('mcp_url', url(MCP_URL))
            ->where('connect_url', url(MCP_PAGE_URL))
            ->where('update_url', url('/support/admin/settings/mcp'))
        );
});

it('saves the MCP settings to the settings store', function () {
    $this->actingAs($this->createAdmin())
        ->post('/support/admin/settings/mcp', [
            'mcp_enabled' => true,
            'mcp_allow_customer_replies' => true,
            'mcp_allow_ticket_updates' => false,
        ])
        ->assertRedirect();

    expect(EscalatedSettings::get('mcp_enabled'))->toBe('1')
        ->and(EscalatedSettings::get('mcp_allow_customer_replies'))->toBe('1')
        ->and(EscalatedSettings::get('mcp_allow_ticket_updates'))->toBe('0');
});

it('validates the MCP settings', function () {
    $this->actingAs($this->createAdmin())
        ->post('/support/admin/settings/mcp', ['mcp_enabled' => 'maybe'])
        ->assertSessionHasErrors(['mcp_enabled', 'mcp_allow_customer_replies', 'mcp_allow_ticket_updates']);

    expect(EscalatedSettings::get('mcp_enabled'))->toBeNull();
});

it('keeps the MCP settings from agents', function () {
    $this->actingAs($this->agent)->get('/support/admin/settings/mcp')->assertForbidden();
    $this->actingAs($this->agent)->post('/support/admin/settings/mcp', ['mcp_enabled' => true])->assertForbidden();
});

it('links the MCP settings page from the main settings page', function () {
    $this->actingAs($this->createAdmin())->get('/support/admin/settings')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Escalated/Admin/Settings', false)
            ->where('setting_pages.0.key', 'mcp')
            ->where('setting_pages.0.url', url('/support/admin/settings/mcp'))
        );
});

it('sends both pages exactly the props their components declare', function () {
    EscalatedSettings::set('mcp_enabled', '1');
    $manifest = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/escalated-pages.json'), true, flags: JSON_THROW_ON_ERROR);
    $sent = function (string $url, mixed $user): array {
        $props = test()->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
            ->get($url)->assertOk()->json('props');
        $keys = array_values(array_diff(array_keys($props), ['errors', 'auth', 'flash', 'escalated', 'ziggy']));
        sort($keys);

        return $keys;
    };

    expect($sent(MCP_PAGE_URL, $this->agent))->toBe($manifest['props']['Escalated/Agent/ConnectAiAssistant']['props'])
        ->and($sent('/support/admin/settings/mcp', $this->createAdmin()))->toBe($manifest['props']['Escalated/Admin/Settings/Mcp']['props']);
});

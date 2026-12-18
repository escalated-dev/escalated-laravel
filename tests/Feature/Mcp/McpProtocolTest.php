<?php

/*
 * The MCP endpoint's transport and protocol (docs/mcp.md): stateless
 * Streamable HTTP, one JSON-RPC 2.0 message per POST, protocol revisions
 * 2025-06-18 and 2025-03-26.
 */

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Support\Facades\Gate;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    config(['escalated.mcp.enabled' => true]);
    $this->agent = $this->createAgent();
    $this->token = mcpToken($this->agent);
});

// --- Off by default ----------------------------------------------------------

it('is off by default and answers 404, token or not', function () {
    config(['escalated.mcp.enabled' => false]);

    mcpRpc($this->token, 'initialize', ['protocolVersion' => '2025-06-18'])->assertNotFound();
    mcpRaw(null, '{}')->assertNotFound();
    $this->getJson(MCP_URL)->assertNotFound();
});

it('follows the admin setting over the config fallback', function () {
    config(['escalated.mcp.enabled' => false]);
    EscalatedSettings::set('mcp_enabled', '1');

    mcpRpc($this->token, 'ping')->assertOk();

    config(['escalated.mcp.enabled' => true]);
    EscalatedSettings::set('mcp_enabled', '0');

    mcpRpc($this->token, 'ping')->assertNotFound();
});

// --- Authentication ----------------------------------------------------------

it('answers 401 with a Bearer challenge without a token', function () {
    mcpRaw(null, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']))
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer realm="escalated"');
});

it('answers 401 with a Bearer challenge for a bad or expired token', function () {
    mcpRpc('not-a-token', 'ping')
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer realm="escalated"');

    $expired = ApiToken::createToken($this->agent, 'Old', ['agent'], now()->subDay())['plainTextToken'];
    mcpRpc($expired, 'ping')
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer realm="escalated"');
});

it('refuses a token whose owner is no longer an agent', function () {
    $customer = $this->createTestUser(['email' => 'customer@example.com']);

    mcpRpc(mcpToken($customer), 'ping')->assertForbidden();
});

it('accepts any staff API token with the agent ability', function () {
    $token = ApiToken::createToken($this->agent, 'Admin-made token', ['agent'])['plainTextToken'];

    mcpRpc($token, 'ping')->assertOk();
});

it('refuses a token without the agent ability', function () {
    $token = ApiToken::createToken($this->agent, 'Narrow', ['something-else'])['plainTextToken'];

    mcpRpc($token, 'ping')->assertForbidden();
});

it('keeps MCP tokens off the rest of the staff API', function () {
    $this->getJson('/support/api/v1/tickets', ['Authorization' => 'Bearer '.$this->token])
        ->assertForbidden()
        ->assertJsonPath('message', 'This token only works with the MCP endpoint.');

    // It may still revoke itself.
    $this->postJson('/support/api/v1/auth/revoke', [], ['Authorization' => 'Bearer '.$this->token])->assertNoContent();
    mcpRpc($this->token, 'ping')->assertStatus(401);
});

it('shares the staff API rate limit', function () {
    config(['escalated.api.rate_limit' => 2]);

    mcpRpc($this->token, 'ping')->assertOk();
    mcpRpc($this->token, 'ping')->assertOk();
    mcpRpc($this->token, 'ping')->assertStatus(429);
});

it('refuses a browser origin that is not this app, and allows listed ones', function () {
    mcpRpc($this->token, 'ping', [], ['Origin' => 'https://evil.example'])->assertForbidden();
    mcpRpc($this->token, 'ping', [], ['Origin' => 'http://localhost'])->assertOk();

    config(['escalated.mcp.allowed_origins' => ['https://tools.example.com']]);
    mcpRpc($this->token, 'ping', [], ['Origin' => 'https://tools.example.com'])->assertOk();
});

// --- Lifecycle ---------------------------------------------------------------

it('initializes with the version the client asked for when it is supported', function (string $version) {
    mcpRpc($this->token, 'initialize', [
        'protocolVersion' => $version,
        'capabilities' => new stdClass,
        'clientInfo' => ['name' => 'test', 'version' => '1.0.0'],
    ])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('result.protocolVersion', $version)
        ->assertJsonPath('result.capabilities.tools.listChanged', false)
        ->assertJsonPath('result.serverInfo.name', 'escalated')
        ->assertJsonPath('result.serverInfo.title', 'Escalated')
        ->assertJsonStructure(['result' => ['serverInfo' => ['version'], 'instructions']]);
})->with(['2025-06-18', '2025-03-26']);

it('answers its latest version to a version it does not support', function () {
    mcpRpc($this->token, 'initialize', ['protocolVersion' => '2099-01-01', 'capabilities' => new stdClass])
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-06-18');
});

it('refuses initialize without a protocol version', function () {
    mcpRpc($this->token, 'initialize', ['capabilities' => ['roots' => new stdClass]])
        ->assertOk()
        ->assertJsonPath('error.code', -32602)
        ->assertJsonPath('error.data.supported', ['2025-06-18', '2025-03-26']);
});

it('issues no session id', function () {
    $response = mcpRpc($this->token, 'initialize', ['protocolVersion' => '2025-06-18']);

    expect($response->headers->has('Mcp-Session-Id'))->toBeFalse();
});

it('accepts notifications with 202 and no body', function (string $method) {
    $response = mcpRpc($this->token, $method, [], [], null)->assertStatus(202);

    expect($response->getContent())->toBe('');
})->with(['notifications/initialized', 'notifications/cancelled', 'notifications/anything']);

it('accepts a client response with 202', function () {
    $response = mcpRaw($this->token, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => new stdClass]))->assertStatus(202);

    expect($response->getContent())->toBe('');
});

it('answers ping with an empty object', function () {
    $response = mcpRpc($this->token, 'ping', [], [], 'abc')->assertOk()->assertJsonPath('id', 'abc');

    expect($response->getContent())->toBe('{"jsonrpc":"2.0","id":"abc","result":{}}');
});

it('answers an unknown method with -32601', function () {
    mcpRpc($this->token, 'resources/list')
        ->assertOk()
        ->assertJsonPath('error.code', -32601)
        ->assertJsonPath('id', 1);
});

it('answers GET and DELETE with 405', function (string $method) {
    $this->call($method, MCP_URL, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'HTTP_ACCEPT' => 'text/event-stream'])
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST');
})->with(['GET', 'DELETE']);

it('refuses an unsupported MCP-Protocol-Version header with 400', function () {
    mcpRpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '1999-01-01'])
        ->assertStatus(400)
        ->assertJsonPath('error.code', -32600);

    mcpRpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '2025-03-26'])->assertOk();
    mcpRpc($this->token, 'tools/list', [], ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
});

// --- Malformed JSON-RPC ------------------------------------------------------

it('answers a body that is not JSON with a -32700 parse error', function () {
    mcpRaw($this->token, '{"jsonrpc": "2.0", "id": 1,')
        ->assertStatus(400)
        ->assertJsonPath('error.code', -32700)
        ->assertJsonPath('id', null);
});

it('answers malformed JSON-RPC with -32600', function (string $body) {
    mcpRaw($this->token, $body)
        ->assertStatus(400)
        ->assertJsonPath('error.code', -32600);
})->with([
    'no jsonrpc' => '{"id": 1, "method": "ping"}',
    'wrong version' => '{"jsonrpc": "1.0", "id": 1, "method": "ping"}',
    'null id' => '{"jsonrpc": "2.0", "id": null, "method": "ping"}',
    'object id' => '{"jsonrpc": "2.0", "id": {"a": 1}, "method": "ping"}',
    'no method' => '{"jsonrpc": "2.0", "id": 1}',
    'numeric method' => '{"jsonrpc": "2.0", "id": 1, "method": 5}',
    'a string' => '"ping"',
    'empty object' => '{}',
    'batch' => '[{"jsonrpc": "2.0", "id": 1, "method": "ping"}]',
]);

it('answers params that are not an object with -32602', function () {
    mcpRaw($this->token, '{"jsonrpc": "2.0", "id": 3, "method": "tools/list", "params": [1, 2]}')
        ->assertOk()
        ->assertJsonPath('id', 3)
        ->assertJsonPath('error.code', -32602);
});

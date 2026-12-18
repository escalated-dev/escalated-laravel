<?php

use Escalated\Laravel\Models\ApiToken;
use Illuminate\Testing\TestResponse;

const MCP_URL = '/support/api/v1/mcp';

/** A token of the kind the connect page makes, for this user. */
function mcpToken(mixed $user): string
{
    return ApiToken::createToken($user, 'MCP: Test', ['agent'], null, 'mcp')['plainTextToken'];
}

/** POST one JSON-RPC request to the MCP endpoint. */
function mcpRpc(string $token, string $method, array $params = [], array $headers = [], int|string|null $id = 1): TestResponse
{
    $message = ['jsonrpc' => '2.0', 'method' => $method];
    if ($id !== null) {
        $message['id'] = $id;
    }
    if ($params !== []) {
        $message['params'] = $params;
    }

    return test()->postJson(MCP_URL, $message, array_merge([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
    ], $headers));
}

/** POST a raw body. */
function mcpRaw(?string $token, string $body, array $headers = []): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', MCP_URL, [], [], [], $server, $body);
}

/** Call a tool; returns the JSON-RPC result. */
function mcpTool(string $token, string $name, array $arguments = []): array
{
    return mcpRpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments])
        ->assertOk()
        ->json('result');
}

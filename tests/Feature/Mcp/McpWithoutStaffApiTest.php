<?php

namespace Escalated\Laravel\Tests\Feature\Mcp;

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The MCP server does not need the staff API (escalated.api.enabled): an
 * admin turning MCP on is enough.
 */
class McpWithoutStaffApiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('escalated.api.enabled', false);
    }

    public function test_the_endpoint_works_with_the_staff_api_off(): void
    {
        Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
        config(['escalated.mcp.enabled' => true]);

        $this->assertFalse(Route::has('escalated.api.tickets.index'));
        $this->assertTrue(Route::has('escalated.api.mcp'));

        $token = ApiToken::createToken($this->createAgent(), 'MCP: Test', ['agent'], null, 'mcp')['plainTextToken'];

        $this->postJson('/support/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('id', 1);
    }

    public function test_the_endpoint_answers_404_while_mcp_is_off(): void
    {
        $this->postJson('/support/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertNotFound();
    }
}

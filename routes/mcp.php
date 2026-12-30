<?php

use Escalated\Laravel\Http\Controllers\Api\McpController;
use Escalated\Laravel\Http\Middleware\ApiRateLimit;
use Escalated\Laravel\Http\Middleware\AuthenticateApiToken;
use Escalated\Laravel\Http\Middleware\EnforceRoutePermissions;
use Escalated\Laravel\Http\Middleware\GuardMcpEndpoint;
use Escalated\Laravel\Http\Middleware\LimitRefusedTokens;
use Illuminate\Support\Facades\Route;

// The MCP server (docs/mcp.md). Registered whether or not the staff API is
// on; GuardMcpEndpoint answers 404 until an admin turns MCP on. Same token
// check and rate limit as the staff API; each tool checks its own
// permissions.
Route::middleware([GuardMcpEndpoint::class, LimitRefusedTokens::class, AuthenticateApiToken::class.':agent', ApiRateLimit::class, EnforceRoutePermissions::class])
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::match(['get', 'post', 'delete'], '/mcp', McpController::class)->name('escalated.api.mcp');
    });

<?php

use Escalated\Laravel\Http\Controllers\Api\AuthController;
use Escalated\Laravel\Http\Controllers\Api\DashboardController;
use Escalated\Laravel\Http\Controllers\Api\ExtensionAuthController;
use Escalated\Laravel\Http\Controllers\Api\MetaController;
use Escalated\Laravel\Http\Controllers\Api\ReportController;
use Escalated\Laravel\Http\Controllers\Api\ResourceController;
use Escalated\Laravel\Http\Controllers\Api\TicketController;
use Escalated\Laravel\Http\Controllers\Api\TicketSubjectController;
use Escalated\Laravel\Http\Middleware\ApiRateLimit;
use Escalated\Laravel\Http\Middleware\AuthenticateApiToken;
use Escalated\Laravel\Http\Middleware\EnforceRoutePermissions;
use Escalated\Laravel\Http\Middleware\LimitRefusedTokens;
use Escalated\Laravel\Http\Middleware\ResolveTicketByReference;
use Illuminate\Support\Facades\Route;

// Public discovery endpoint: no token required, an optional Bearer token only
// adds backend_version to the answer.
Route::middleware('throttle:60,1')
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::get('/meta', MetaController::class)->name('escalated.api.meta');
    });

// Browser extension sign-in: one-time code + PKCE verifier for an agent token.
// No token; 10 a minute per IP, counted apart from other throttled routes.
Route::middleware('throttle:10,1,escalated-auth-exchange:')
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::post('/auth/exchange', [ExtensionAuthController::class, 'exchange'])->name('escalated.api.auth.exchange');
    });

// Any valid token may revoke itself, whatever its abilities.
Route::middleware([LimitRefusedTokens::class, AuthenticateApiToken::class, ApiRateLimit::class])
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::post('/auth/revoke', [AuthController::class, 'revoke'])->name('escalated.api.auth.revoke');
    });

// Agent-level routes (require 'agent' ability)
Route::middleware([LimitRefusedTokens::class, AuthenticateApiToken::class.':agent', ApiRateLimit::class, EnforceRoutePermissions::class])
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::post('/auth/validate', [AuthController::class, 'validate'])->name('escalated.api.auth.validate');

        Route::get('/dashboard', DashboardController::class)->name('escalated.api.dashboard');

        Route::get('/tickets', [TicketController::class, 'index'])->name('escalated.api.tickets.index');
        Route::post('/tickets', [TicketController::class, 'store'])->name('escalated.api.tickets.store');

        Route::middleware(ResolveTicketByReference::class)->group(function () {
            Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('escalated.api.tickets.show');
            Route::get('/tickets/{ticket}/subjects', [TicketSubjectController::class, 'index'])->name('escalated.api.tickets.subjects.index');
            Route::put('/tickets/{ticket}/subjects', [TicketSubjectController::class, 'update'])->name('escalated.api.tickets.subjects.update');
            Route::post('/tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('escalated.api.tickets.reply');
            Route::patch('/tickets/{ticket}/status', [TicketController::class, 'status'])->name('escalated.api.tickets.status');
            Route::patch('/tickets/{ticket}/priority', [TicketController::class, 'priority'])->name('escalated.api.tickets.priority');
            Route::post('/tickets/{ticket}/assign', [TicketController::class, 'assign'])->name('escalated.api.tickets.assign');
            Route::post('/tickets/{ticket}/follow', [TicketController::class, 'follow'])->name('escalated.api.tickets.follow');
            Route::post('/tickets/{ticket}/macro', [TicketController::class, 'applyMacro'])->name('escalated.api.tickets.macro');
            Route::post('/tickets/{ticket}/actions/{action}', [TicketController::class, 'customAction'])->name('escalated.api.tickets.custom-action');
            Route::post('/tickets/{ticket}/tags', [TicketController::class, 'tags'])->name('escalated.api.tickets.tags');
        });

        Route::get('/agents', [ResourceController::class, 'agents'])->name('escalated.api.agents');
        Route::get('/departments', [ResourceController::class, 'departments'])->name('escalated.api.departments');
        Route::get('/tags', [ResourceController::class, 'tags'])->name('escalated.api.tags');
        Route::get('/canned-responses', [ResourceController::class, 'cannedResponses'])->name('escalated.api.canned-responses');
        Route::get('/macros', [ResourceController::class, 'macros'])->name('escalated.api.macros');

        Route::get('/realtime/config', [ResourceController::class, 'realtimeConfig'])->name('escalated.api.realtime');
    });

// Admin-level routes (require 'admin' ability)
Route::middleware([LimitRefusedTokens::class, AuthenticateApiToken::class.':admin', ApiRateLimit::class, EnforceRoutePermissions::class])
    ->prefix(config('escalated.api.prefix', 'support/api/v1'))
    ->group(function () {
        Route::middleware(ResolveTicketByReference::class)->group(function () {
            Route::delete('/tickets/{ticket}', [TicketController::class, 'destroy'])->name('escalated.api.tickets.destroy');
        });

        // Report API endpoints
        Route::get('/reports/summary', [ReportController::class, 'summary'])->name('escalated.api.reports.summary');
        Route::get('/reports/export/{type}', [ReportController::class, 'export'])->name('escalated.api.reports.export');
    });

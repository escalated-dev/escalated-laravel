<?php

use Escalated\Laravel\Http\Controllers\Api\MobileAuthController;
use Escalated\Laravel\Http\Controllers\Api\MobileGuestTicketController;
use Escalated\Laravel\Http\Controllers\Api\MobileKnowledgeBaseController;
use Escalated\Laravel\Http\Controllers\Api\MobileResourceController;
use Escalated\Laravel\Http\Controllers\Api\MobileTicketController;
use Escalated\Laravel\Http\Controllers\Guest\VerificationController;
use Escalated\Laravel\Http\Middleware\ApiRateLimit;
use Escalated\Laravel\Http\Middleware\AuthenticateApiToken;
use Escalated\Laravel\Http\Middleware\GuestPrivacyHeaders;
use Escalated\Laravel\Http\Middleware\LimitRefusedTokens;
use Escalated\Laravel\Http\Middleware\OptionalApiToken;
use Escalated\Laravel\Http\Middleware\ResolveTicketByReference;
use Illuminate\Support\Facades\Route;

// Public routes, limited per IP.
Route::prefix(config('escalated.api.mobile_prefix', 'support/api/v1/mobile'))
    ->middleware(ApiRateLimit::class)
    ->group(function () {
        Route::post('/auth/login', [MobileAuthController::class, 'login'])->name('escalated.api.mobile.auth.login');
        Route::post('/auth/register', [MobileAuthController::class, 'register'])->name('escalated.api.mobile.auth.register');

        Route::get('/departments', [MobileResourceController::class, 'departments'])->name('escalated.api.mobile.departments');

        // A public knowledge base needs no token; one sent anyway identifies the reader.
        Route::middleware(OptionalApiToken::class)->group(function () {
            Route::get('/kb/articles', [MobileKnowledgeBaseController::class, 'index'])->name('escalated.api.mobile.kb.index');
            Route::get('/kb/articles/{slug}', [MobileKnowledgeBaseController::class, 'show'])->name('escalated.api.mobile.kb.show');
            Route::post('/kb/articles/{slug}/rate', [MobileKnowledgeBaseController::class, 'rate'])->name('escalated.api.mobile.kb.rate');
            Route::get('/kb/categories', [MobileKnowledgeBaseController::class, 'categories'])->name('escalated.api.mobile.kb.categories');
        });

        Route::middleware([GuestPrivacyHeaders::class, 'throttle:escalated-guest-requests'])->group(function () {
            Route::post('/guest/verification', [VerificationController::class, 'store'])->middleware('throttle:escalated-guest-submissions')->name('escalated.api.mobile.guest.verification');
            Route::post('/guest/lookup', [VerificationController::class, 'lookup'])->middleware('throttle:escalated-guest-replies')->name('escalated.api.mobile.guest.lookup');
            Route::post('/guest/tickets', [MobileGuestTicketController::class, 'store'])->middleware('throttle:escalated-guest-submissions')->name('escalated.api.mobile.guest.tickets.store');
            Route::get('/guest/tickets/{token}', [MobileGuestTicketController::class, 'show'])->name('escalated.api.mobile.guest.tickets.show');
            Route::post('/guest/tickets/{token}/replies', [MobileGuestTicketController::class, 'reply'])->middleware('throttle:escalated-guest-replies')->name('escalated.api.mobile.guest.tickets.reply');
        });

        // Here, not below: refreshes are limited per IP.
        Route::post('/auth/refresh', [MobileAuthController::class, 'refresh'])->middleware([LimitRefusedTokens::class, AuthenticateApiToken::class.':customer'])->name('escalated.api.mobile.auth.refresh');
    });

// Signed-in routes, limited per token, and per IP for tokens that are refused.
Route::prefix(config('escalated.api.mobile_prefix', 'support/api/v1/mobile'))
    ->middleware([LimitRefusedTokens::class, AuthenticateApiToken::class.':customer', ApiRateLimit::class])
    ->group(function () {
        Route::post('/auth/logout', [MobileAuthController::class, 'logout'])->name('escalated.api.mobile.auth.logout');
        Route::post('/auth/validate', [MobileAuthController::class, 'validateToken'])->name('escalated.api.mobile.auth.validate');
        Route::get('/auth/me', [MobileAuthController::class, 'me'])->name('escalated.api.mobile.auth.me');
        Route::put('/auth/profile', [MobileAuthController::class, 'updateProfile'])->name('escalated.api.mobile.auth.profile');

        Route::get('/tickets', [MobileTicketController::class, 'index'])->name('escalated.api.mobile.tickets.index');
        Route::post('/tickets', [MobileTicketController::class, 'store'])->name('escalated.api.mobile.tickets.store');

        Route::middleware(ResolveTicketByReference::class)->group(function () {
            Route::get('/tickets/{ticket}', [MobileTicketController::class, 'show'])->name('escalated.api.mobile.tickets.show');
            Route::post('/tickets/{ticket}/replies', [MobileTicketController::class, 'reply'])->name('escalated.api.mobile.tickets.reply');
            Route::post('/tickets/{ticket}/close', [MobileTicketController::class, 'close'])->name('escalated.api.mobile.tickets.close');
            Route::post('/tickets/{ticket}/reopen', [MobileTicketController::class, 'reopen'])->name('escalated.api.mobile.tickets.reopen');
            Route::post('/tickets/{ticket}/rate', [MobileTicketController::class, 'rate'])->name('escalated.api.mobile.tickets.rate');
        });
    });

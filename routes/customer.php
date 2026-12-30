<?php

use Escalated\Laravel\Http\Controllers\Customer\KnowledgeBaseController;
use Escalated\Laravel\Http\Controllers\Customer\TicketController;
use Escalated\Laravel\Http\Controllers\SatisfactionRatingController;
use Escalated\Laravel\Http\Middleware\RecordCustomerPresence;
use Escalated\Laravel\Http\Middleware\ResolveTicketByReference;
use Illuminate\Support\Facades\Route;

// The portal and its knowledge base accept any signed-in user. A host makes
// them staff-only by adding a guard through routes.customer_middleware (e.g.
// 'can:escalated-agent'). It runs after routes.middleware and before presence
// is recorded, so a refused user is not seen as an online customer.
Route::middleware([
    ...config('escalated.routes.middleware', ['web', 'auth']),
    ...(array) config('escalated.routes.customer_middleware', []),
    RecordCustomerPresence::class,
])
    ->prefix(config('escalated.routes.prefix', 'support'))
    ->group(function () {
        Route::get('/', [TicketController::class, 'index'])->name('escalated.customer.tickets.index');
        Route::get('/create', [TicketController::class, 'create'])->name('escalated.customer.tickets.create');
        Route::post('/', [TicketController::class, 'store'])->middleware('throttle:escalated-customer-tickets')->name('escalated.customer.tickets.store');

        // Knowledge Base
        Route::get('/kb', [KnowledgeBaseController::class, 'index'])->name('escalated.customer.kb.index');
        Route::get('/kb/{slug}', [KnowledgeBaseController::class, 'show'])->name('escalated.customer.kb.show');
        Route::post('/kb/{slug}/feedback', [KnowledgeBaseController::class, 'feedback'])->name('escalated.customer.kb.feedback');

        // A reference is the ticket_reference_prefix setting (any letters
        // and digits), a dash and the zero-padded id; see
        // Ticket::generateReference().
        Route::middleware(ResolveTicketByReference::class)
            ->where(['ticket' => '[A-Za-z0-9]+-[0-9]+|[0-9]+'])
            ->group(function () {
                Route::get('/{ticket}', [TicketController::class, 'show'])->name('escalated.customer.tickets.show');
                Route::post('/{ticket}/reply', [TicketController::class, 'reply'])->middleware('throttle:escalated-customer-replies')->name('escalated.customer.tickets.reply');
                Route::post('/{ticket}/close', [TicketController::class, 'close'])->name('escalated.customer.tickets.close');
                Route::post('/{ticket}/reopen', [TicketController::class, 'reopen'])->name('escalated.customer.tickets.reopen');
                Route::post('/{ticket}/rate', [SatisfactionRatingController::class, 'store'])->name('escalated.customer.tickets.rate');
            });
    });

<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * The reference prefix setting accepts any letters and digits (alpha_num), so
 * the customer portal must open every reference Ticket::generateReference()
 * can make from it, not only upper-case ones.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Route::get('/login', fn () => 'login')->name('login');
});

it('opens a portal ticket whose reference uses the saved prefix', function (string $prefix) {
    EscalatedSettings::set('ticket_reference_prefix', $prefix);

    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create([
        'reference' => null,
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->getKey(),
    ])->fresh();

    expect($ticket->reference)->toStartWith($prefix.'-');

    $this->actingAs($user)
        ->get(route('escalated.customer.tickets.show', $ticket->reference))
        ->assertOk();

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), ['body' => 'Hello'])
        ->assertRedirect();
})->with(['ESC', 'Help', 'help', 'HD2', '2024']);

it('keeps the portal create page ahead of the ticket route', function () {
    $user = $this->createTestUser();

    $this->actingAs($user)->get(route('escalated.customer.tickets.create'))->assertOk();
    expect(route('escalated.customer.tickets.create'))->toEndWith('/support/create');
});

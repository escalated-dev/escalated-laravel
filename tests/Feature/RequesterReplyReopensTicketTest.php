<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * A requester replying to a resolved ticket reopens it, as an inbound email
 * reply does. Left resolved, escalated:close-resolved would close a ticket the
 * customer is still talking about.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Route::get('/login', fn () => 'login')->name('login');
});

function requesterReplyTicket($user, TicketStatus $status): Ticket
{
    return Ticket::factory()->create([
        'requester_type' => $user?->getMorphClass(),
        'requester_id' => $user?->getKey(),
        'status' => $status,
        'resolved_at' => $status === TicketStatus::Resolved ? now()->subDay() : null,
        'closed_at' => $status === TicketStatus::Closed ? now()->subDay() : null,
    ]);
}

it('reopens a resolved ticket when the customer replies in the portal', function () {
    $user = $this->createTestUser();
    $ticket = requesterReplyTicket($user, TicketStatus::Resolved);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), ['body' => 'Still broken.'])
        ->assertRedirect();

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Reopened)
        ->and($ticket->resolved_at)->toBeNull();
    expect(Reply::where('ticket_id', $ticket->id)->where('body', 'Still broken.')->exists())->toBeTrue();
});

it('reopens a closed ticket when the customer replies in the portal, as an email reply does', function () {
    $user = $this->createTestUser();
    $ticket = requesterReplyTicket($user, TicketStatus::Closed);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), ['body' => 'One more thing.'])
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Reopened);
});

it('leaves an open ticket status alone when the customer replies', function () {
    $user = $this->createTestUser();
    $ticket = requesterReplyTicket($user, TicketStatus::InProgress);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), ['body' => 'Any news?'])
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe(TicketStatus::InProgress);
});

it('reopens a resolved ticket when the customer replies through the mobile api', function () {
    $user = $this->createTestUser();
    $token = ApiToken::createToken($user, 'Mobile Token', ['customer'])['plainTextToken'];
    $ticket = requesterReplyTicket($user, TicketStatus::Resolved);

    $this->postJson("/support/api/v1/mobile/tickets/{$ticket->reference}/replies", [
        'body' => 'Still broken.',
    ], ['Authorization' => 'Bearer '.$token])->assertStatus(201);

    expect($ticket->fresh()->status)->toBe(TicketStatus::Reopened);
});

it('reopens a resolved ticket when the guest replies', function () {
    $ticket = requesterReplyTicket(null, TicketStatus::Resolved);
    $token = $this->guestToken($ticket);

    $this->post(route('escalated.guest.tickets.reply', $token), ['body' => 'Still broken.'])
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Reopened);
});

it('reopens a resolved ticket when the guest replies through the mobile api', function () {
    $ticket = requesterReplyTicket(null, TicketStatus::Resolved);
    $token = $this->guestToken($ticket);

    $this->postJson("/support/api/v1/mobile/guest/tickets/{$token}/replies", [
        'email' => 'guest@example.com',
        'body' => 'Still broken.',
    ])->assertStatus(201);

    expect($ticket->fresh()->status)->toBe(TicketStatus::Reopened);
});

it('still refuses a guest reply on a closed ticket', function () {
    $ticket = requesterReplyTicket(null, TicketStatus::Closed);
    $token = $this->guestToken($ticket);

    $this->post(route('escalated.guest.tickets.reply', $token), ['body' => 'Hello?'])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
    expect(Reply::where('ticket_id', $ticket->id)->count())->toBe(0);
});

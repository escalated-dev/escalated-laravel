<?php

use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Exceptions\UserNotTicketableException;
use Escalated\Laravel\Http\Middleware\EnforceRoutePermissions;
use Escalated\Laravel\Http\Middleware\EnsureIsAdmin;
use Escalated\Laravel\Http\Middleware\EnsureTicketableActor;
use Escalated\Laravel\Http\Middleware\RequireTwoFactor;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Tests\EmbedHostGateTestCase;
use Escalated\Laravel\Tests\Fixtures\EmbedHostMiddleware;
use Escalated\Laravel\Tests\Fixtures\PlainUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * replace_admin_gate (ADR 2026-11-05-embeddable-admin): only when the host
 * opts in does its own middleware replace Escalated's admin gate, and only on
 * the embedded admin routes. Two-factor and route permissions still apply.
 */
uses(EmbedHostGateTestCase::class);

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
});

it('lets the host gate alone decide who reaches the embedded admin', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);

    $this->actingAs($owner)->get('/backoffice/helpdesk/tags')->assertOk();
    expect(Escalated::adminNavigation($owner))->not->toBeEmpty();
});

it('refuses an Escalated admin the host gate refuses', function () {
    $this->actingAs($this->createAdmin())->get('/backoffice/helpdesk/tags')->assertForbidden();
});

it('drops only the admin gate from the embedded routes', function () {
    $middleware = Route::getRoutes()->getByName('escalated.admin.tags.index')->gatherMiddleware();

    expect($middleware)->not->toContain(EnsureIsAdmin::class)
        ->and($middleware)->toContain(RequireTwoFactor::class, EnforceRoutePermissions::class, EmbedHostMiddleware::class.':owner');
});

it('keeps Escalated\'s gates on the agent panel', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);

    $this->actingAs($owner)->get('/support/agent')->assertForbidden();
});

it('keeps the Ticketable check in place of the admin gate', function () {
    $middleware = Route::getRoutes()->getByName('escalated.admin.tickets.reply')->gatherMiddleware();

    expect($middleware)->toContain(EnsureTicketableActor::class);
});

it('explains a missing Ticketable contract on an embedded admin action', function () {
    $owner = PlainUser::create([
        'name' => 'Owner', 'email' => EmbedHostMiddleware::OWNER_EMAIL, 'password' => 'x',
        'is_agent' => true, 'is_admin' => true,
    ]);
    $ticket = Ticket::factory()->create();

    $this->withoutExceptionHandling();
    $thrown = null;
    try {
        $this->actingAs($owner)->post('/backoffice/helpdesk/tickets/'.$ticket->reference.'/reply', ['body' => 'Hello']);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(UserNotTicketableException::class)
        ->and($thrown->getMessage())->toContain(PlainUser::class);
});

it('still lets a Ticketable host owner act in the embedded admin', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL, 'is_agent' => true, 'is_admin' => true]);
    $ticket = Ticket::factory()->create();

    $this->actingAs($owner)
        ->post('/backoffice/helpdesk/tickets/'.$ticket->reference.'/reply', ['body' => 'Hello'])
        ->assertRedirect();
});

it('lets an owner the host admits work on tickets without an Escalated staff flag', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => 'low']);
    $other = Ticket::factory()->create();
    $url = '/backoffice/helpdesk/tickets/'.$ticket->reference;
    $this->actingAs($owner);

    $this->get($url)->assertOk();
    $this->post($url.'/reply', ['body' => 'Hello'])->assertRedirect();
    $this->post($url.'/note', ['body' => 'Note'])->assertRedirect();
    $this->post($url.'/priority', ['priority' => 'high'])->assertRedirect();
    $this->post($url.'/status', ['status' => 'closed'])->assertRedirect();
    $this->post('/backoffice/helpdesk/tickets/bulk', ['ticket_ids' => [$other->id], 'action' => 'delete'])->assertRedirect();

    expect($ticket->fresh()->only(['status', 'priority']))->toBe(['status' => TicketStatus::Closed, 'priority' => TicketPriority::High])
        ->and($ticket->replies()->count())->toBe(2)
        ->and(Ticket::find($other->id))->toBeNull();
});

it('honors a host ticket policy for an owner the host admits', function () {
    Gate::before(fn ($user, $ability) => $ability === 'update' ? false : null);
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);
    $ticket = Ticket::factory()->create();

    $this->actingAs($owner)
        ->post('/backoffice/helpdesk/tickets/'.$ticket->reference.'/priority', ['priority' => 'high'])
        ->assertForbidden();
});

it('counts the host approval only for that owner and only on the embedded admin routes', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);
    $customer = $this->createTestUser(['email' => 'customer@example.com']);
    $ticket = Ticket::factory()->create();

    $this->actingAs($owner)->get('/backoffice/helpdesk/tickets/'.$ticket->reference)->assertOk();
    // The last handled request is the embedded one: the owner may, nobody else.
    expect(Gate::forUser($owner)->allows('update', $ticket))->toBeTrue()
        ->and(Gate::forUser($customer)->allows('update', $ticket))->toBeFalse()
        ->and(Gate::forUser($customer)->allows('view', $ticket))->toBeFalse();

    $this->get('/support/agent/tickets/'.$ticket->reference)->assertForbidden();
    $this->get(route('escalated.customer.tickets.show', $ticket->reference))->assertForbidden();
    expect(Gate::forUser($owner)->allows('view', $ticket))->toBeFalse();

    config(['escalated.ui.embed.replace_admin_gate' => false]);
    request()->attributes->set(EmbedConfig::REQUEST_ATTRIBUTE, true);
    expect(Gate::forUser($owner)->allows('view', $ticket))->toBeFalse();
});

it('refuses a chat accepted by an owner who is not staff, unless the agent scope lists them', function () {
    $owner = $this->createTestUser(['email' => EmbedHostMiddleware::OWNER_EMAIL]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null]);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);
    $url = '/backoffice/helpdesk/chat/'.$session->id.'/accept';

    $this->actingAs($owner)->postJson($url)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only staff who can see the ticket can accept this chat.');
    expect($session->fresh()->agent_id)->toBeNull();

    config(['escalated.authorization.agent_scope' => fn ($query) => $query->where('email', EmbedHostMiddleware::OWNER_EMAIL)]);
    $this->postJson($url)->assertOk();
    expect($session->fresh()->agent_id)->toBe($owner->id);
});

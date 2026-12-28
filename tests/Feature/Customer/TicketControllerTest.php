<?php

use Escalated\Laravel\Drivers\LocalDriver;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\MentionService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);

    Route::get('/login', fn () => 'login')->name('login');
});

it('lists customer tickets', function () {
    $user = $this->createTestUser();
    Ticket::factory()->count(3)->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('escalated.customer.tickets.index'))
        ->assertOk();
});

it('shows create ticket form', function () {
    $user = $this->createTestUser();

    $this->actingAs($user)
        ->get(route('escalated.customer.tickets.create'))
        ->assertOk();
});

it('creates a new ticket', function () {
    $user = $this->createTestUser();

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.store'), [
            'subject' => 'Test ticket',
            'description' => 'This is a test ticket description.',
            'priority' => 'medium',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas(Ticket::class, [
        'subject' => 'Test ticket',
        'requester_id' => $user->id,
    ]);
});

it('shows a ticket', function () {
    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('escalated.customer.tickets.show', $ticket->reference))
        ->assertOk();
});

it('replies to a ticket', function () {
    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), [
            'body' => 'This is my reply.',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas(Reply::class, [
        'ticket_id' => $ticket->id,
        'body' => 'This is my reply.',
    ]);
});

it('closes a ticket', function () {
    config(['escalated.transitions' => [
        'open' => ['in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
    ]]);

    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
        'status' => TicketStatus::Open,
    ]);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.close', $ticket->reference))
        ->assertRedirect();

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Closed);
});

it('requires authentication', function () {
    $this->get(route('escalated.customer.tickets.index'))
        ->assertRedirect();
});

it('limits the length of requester descriptions and replies', function () {
    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create(['requester_type' => $user->getMorphClass(), 'requester_id' => $user->id]);
    $long = str_repeat('a', 65536);
    $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($user, 'Mobile', ['customer'])['plainTextToken']];

    $this->actingAs($user)->post(route('escalated.customer.tickets.store'), ['subject' => 'Long', 'description' => $long])
        ->assertSessionHasErrors('description');
    $this->actingAs($user)->post(route('escalated.customer.tickets.reply', $ticket->reference), ['body' => $long])
        ->assertSessionHasErrors('body');
    $this->postJson(route('escalated.api.mobile.tickets.store'), ['subject' => 'Long', 'description' => $long], $headers)
        ->assertJsonValidationErrors('description');
    $this->postJson(route('escalated.api.mobile.tickets.reply', $ticket->reference), ['body' => $long], $headers)
        ->assertJsonValidationErrors('body');
});

it('looks for mentions in staff replies only', function () {
    $read = [];
    $mentions = Mockery::mock(MentionService::class)->makePartial();
    $mentions->shouldReceive('extractMentions')->andReturnUsing(function (string $body) use (&$read) {
        $read[] = $body;

        return [];
    });
    app()->instance(MentionService::class, $mentions);
    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create(['requester_type' => $user->getMorphClass(), 'requester_id' => $user->id]);

    app(LocalDriver::class)->addReply($ticket, $user, 'Customer @reply');
    app(LocalDriver::class)->addReply($ticket, $this->createAgent(), 'Staff @reply');

    expect($read)->toBe(['Staff @reply']);
});

it('refuses a department that is not active', function () {
    $user = $this->createTestUser();
    $department = Department::factory()->create(['is_active' => false]);
    $headers = ['Authorization' => 'Bearer '.ApiToken::createToken($user, 'Mobile', ['customer'])['plainTextToken']];
    $data = ['subject' => 'Help', 'description' => 'Details', 'department_id' => $department->id];

    $this->actingAs($user)->post(route('escalated.customer.tickets.store'), $data)->assertSessionHasErrors('department_id');
    $this->postJson(route('escalated.api.mobile.tickets.store'), $data, $headers)->assertJsonValidationErrors('department_id');

    $department->update(['is_active' => true]);
    $this->actingAs($user)->post(route('escalated.customer.tickets.store'), $data)->assertSessionHasNoErrors();
    expect(Ticket::where('department_id', $department->id)->count())->toBe(1);
});

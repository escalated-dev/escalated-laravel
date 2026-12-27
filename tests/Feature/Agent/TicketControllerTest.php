<?php

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\InternalNoteAdded;
use Escalated\Laravel\Events\ReplyCreated;
use Escalated\Laravel\Events\TicketCustomActionTriggered;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SideConversation;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\SystemTicketActions;
use Escalated\Laravel\Services\TicketActionRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
});

it('shows agent dashboard', function () {
    $agent = $this->createAgent();

    $this->actingAs($agent)
        ->get(route('escalated.agent.dashboard'))
        ->assertOk();
});

it('lists tickets for agent', function () {
    $agent = $this->createAgent();
    Ticket::factory()->count(5)->create();

    $this->actingAs($agent)
        ->get(route('escalated.agent.tickets.index'))
        ->assertOk();
});

it('shows a ticket for agent', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->get(route('escalated.agent.tickets.show', $ticket->reference))
        ->assertOk();
});

it('exposes configured custom actions on agent ticket show', function () {
    $this->app->bind(EscalatedUiRenderer::class, fn () => new class implements EscalatedUiRenderer
    {
        public function render(string $page, array $props = []): mixed
        {
            return response()->json($props);
        }
    });

    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    app(TicketActionRegistry::class)->register([
        'key' => 'sync-crm',
        'label' => 'Sync CRM',
        'variant' => 'primary',
        'confirmation' => 'Sync this ticket to the CRM?',
        'metadata' => ['icon' => 'refresh-cw'],
    ]);

    $this->actingAs($agent)
        ->get(route('escalated.agent.tickets.show', $ticket->reference))
        ->assertOk()
        ->assertJsonPath('customActions.0.key', 'sync-crm')
        ->assertJsonPath('customActions.0.label', 'Sync CRM')
        ->assertJsonPath('customActions.0.variant', 'primary')
        ->assertJsonPath('customActions.0.confirmation', 'Sync this ticket to the CRM?')
        ->assertJsonPath('customActions.0.metadata.icon', 'refresh-cw')
        ->assertJsonPath('customActions.0.method', 'post');
});

it('agent can reply to ticket', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.reply', $ticket->reference), [
            'body' => 'Agent reply here.',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas(Reply::class, [
        'ticket_id' => $ticket->id,
        'body' => 'Agent reply here.',
        'is_internal_note' => false,
    ]);
});

it('agent can add internal note', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.note', $ticket->reference), [
            'body' => 'Internal note for agents.',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas(Reply::class, [
        'ticket_id' => $ticket->id,
        'is_internal_note' => true,
    ]);
});

it('internal note does not fire reply created event', function () {

    Event::fake([
        ReplyCreated::class,
        InternalNoteAdded::class,
    ]);

    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.note', $ticket->reference), [
            'body' => 'Internal note for agents.',
        ]);

    Event::assertNotDispatched(ReplyCreated::class);
    Event::assertDispatched(InternalNoteAdded::class);

});

it('agent can assign ticket', function () {
    $agent = $this->createAgent();
    $otherAgent = $this->createAgent(['email' => 'agent2@example.com']);
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.assign', $ticket->reference), [
            'agent_id' => $otherAgent->id,
        ])
        ->assertRedirect();

    $ticket->refresh();
    expect($ticket->assigned_to)->toBe($otherAgent->id);
});

it('agent can change status', function () {
    config(['escalated.transitions' => [
        'open' => ['in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
    ]]);

    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.status', $ticket->reference), [
            'status' => 'in_progress',
        ])
        ->assertRedirect();

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::InProgress);
});

it('agent can change priority', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.priority', $ticket->reference), [
            'priority' => 'high',
        ])
        ->assertRedirect();

    $ticket->refresh();
    expect($ticket->priority)->toBe(TicketPriority::High);
});

it('dispatches custom ticket action events for configured actions', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    app(TicketActionRegistry::class)->register([
        'key' => 'sync-crm',
        'label' => 'Sync CRM',
        'metadata' => fn (Ticket $ticket) => ['reference' => $ticket->reference],
    ]);

    Event::fake([TicketCustomActionTriggered::class]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.custom-action', [$ticket->reference, 'sync-crm']), [
            'payload' => ['force' => true],
        ])
        ->assertRedirect();

    Event::assertDispatched(TicketCustomActionTriggered::class, function (TicketCustomActionTriggered $event) use ($ticket, $agent) {
        return $event->ticket->is($ticket)
            && $event->action === 'sync-crm'
            && $event->user->getKey() === $agent->getKey()
            && $event->payload === ['force' => true]
            && $event->metadata === ['reference' => $ticket->reference];
    });
});

it('records an internal note when a custom ticket action is triggered', function () {
    $agent = $this->createAgent(['name' => 'Action Agent']);
    $ticket = Ticket::factory()->create();

    app(TicketActionRegistry::class)->register([
        'key' => 'sync-crm',
        'label' => 'Sync CRM',
    ]);

    Event::fake([InternalNoteAdded::class]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.custom-action', [$ticket->reference, 'sync-crm']))
        ->assertRedirect();

    $this->assertDatabaseHas(Reply::class, [
        'ticket_id' => $ticket->id,
        'author_type' => $agent->getMorphClass(),
        'author_id' => $agent->getKey(),
        'body' => 'Custom action "sync-crm" was triggered by Action Agent.',
        'is_internal_note' => true,
        'type' => 'note',
    ]);

    Event::assertDispatched(InternalNoteAdded::class);
});

it('does not dispatch disabled custom ticket actions', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();

    app(TicketActionRegistry::class)->register([
        'key' => 'sync-crm',
        'label' => 'Sync CRM',
        'enabled' => false,
    ]);

    Event::fake([TicketCustomActionTriggered::class]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.custom-action', [$ticket->reference, 'sync-crm']))
        ->assertForbidden();

    Event::assertNotDispatched(TicketCustomActionTriggered::class);
});

it('denies non-agent access to agent routes', function () {
    $user = $this->createTestUser();

    $this->actingAs($user)
        ->get(route('escalated.agent.dashboard'))
        ->assertForbidden();
});

it('assigns only to staff', function () {
    $agent = $this->createAgent();
    $customer = $this->createTestUser();
    $ticket = Ticket::factory()->create();

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.assign', $ticket->reference), ['agent_id' => $customer->id])
        ->assertRedirect()
        ->assertSessionHasErrors('agent_id');
    $this->post(route('escalated.agent.tickets.bulk'), ['ticket_ids' => [$ticket->id], 'action' => 'assign', 'value' => $customer->id])
        ->assertRedirect();

    $macro = Macro::create(['name' => 'Hand over', 'actions' => [['type' => 'assign', 'value' => $customer->id]], 'is_shared' => true, 'created_by' => $agent->id]);
    $this->post(route('escalated.agent.tickets.macro', $ticket->reference), ['macro_id' => $macro->id])
        ->assertRedirect()
        ->assertSessionHasErrors('agent_id');

    expect(app(SystemTicketActions::class)->assign($ticket, $customer->id))->toBeNull()
        ->and($ticket->fresh()->assigned_to)->toBeNull();
});

it('assigns only to staff who can see the ticket', function () {
    config(['escalated.visibility' => 'department']);
    $admin = $this->createAdmin();
    $outside = $this->createAgent();
    $inside = $this->createAgent(['email' => 'inside@example.com']);
    $department = Department::factory()->create();
    $department->agents()->attach($inside);
    $ticket = Ticket::factory()->create(['department_id' => $department->id, 'assigned_to' => null]);

    $this->actingAs($admin)
        ->post(route('escalated.admin.tickets.assign', $ticket->reference), ['agent_id' => $outside->id])
        ->assertSessionHasErrors('agent_id');
    $this->post(route('escalated.admin.tickets.assign', $ticket->reference), ['agent_id' => $inside->id])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->assigned_to)->toBe($inside->id);
});

it('assigns to users listed by the host agent scope', function () {
    config(['escalated.authorization.agent_scope' => fn ($query) => $query->where('name', 'Scoped')]);
    $scoped = $this->createTestUser(['name' => 'Scoped']);
    $ticket = Ticket::factory()->create();

    $this->actingAs($this->createAgent())
        ->post(route('escalated.agent.tickets.assign', $ticket->reference), ['agent_id' => $scoped->id])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->assigned_to)->toBe($scoped->id);
});

it('automatic assignment skips department members who are not staff', function () {
    $department = Department::factory()->create();
    $former = $this->createTestUser();
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['department_id' => $department->id, 'assigned_to' => null]);
    $department->agents()->attach([$former->id, $agent->id]);

    app(AssignmentService::class)->autoAssign($ticket);

    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
});

it('limits the page size of the ticket lists', function () {
    $this->app->bind(EscalatedUiRenderer::class, fn () => new class implements EscalatedUiRenderer
    {
        public function render(string $page, array $props = []): mixed
        {
            return response()->json($props);
        }
    });
    $admin = $this->createAdmin();

    foreach (['escalated.agent.tickets.index', 'escalated.admin.tickets.index'] as $route) {
        foreach (['5000' => 100, '100' => 100, '7' => 7, '0' => 15, '-3' => 15] as $asked => $used) {
            $this->actingAs($admin)->getJson(route($route, ['per_page' => $asked]))
                ->assertOk()->assertJsonPath('tickets.per_page', $used);
        }
    }
});

it('honors host ticket policies in the panels', function (string $panel) {
    $denied = [];
    Gate::before(function ($user, $ability) use (&$denied) {
        return in_array($ability, $denied, true) ? false : null;
    });
    $admin = $this->createAdmin();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'assigned_to' => null]);
    $note = Reply::create(['ticket_id' => $ticket->id, 'body' => 'Note', 'is_internal_note' => true]);
    $macro = Macro::create(['name' => 'Raise', 'actions' => [['type' => 'priority', 'value' => 'urgent']], 'is_shared' => true, 'created_by' => $admin->id]);
    $url = fn (string $action, array $extra = []) => route("escalated.{$panel}.tickets.{$action}", [$ticket->reference, ...$extra]);
    $this->actingAs($admin);

    $denied = ['view'];
    $this->get($url('show'))->assertForbidden();
    $this->post($url('follow'))->assertForbidden();

    $denied = ['update'];
    $this->post($url('status'), ['status' => 'in_progress'])->assertForbidden();
    $this->post($url('priority'), ['priority' => 'high'])->assertForbidden();
    $this->post($url('tags'), ['tag_ids' => [1]])->assertForbidden();
    $this->post($url('department'), ['department_id' => 1])->assertForbidden();
    $this->post($url('macro'), ['macro_id' => $macro->id])->assertForbidden();
    $this->post($url('pin', [$note->id]))->assertForbidden();
    $this->post($url('snooze'), ['snoozed_until' => now()->addDay()->toDateTimeString()])->assertForbidden();
    $this->post($url('unsnooze'))->assertForbidden();

    $denied = ['reply'];
    $this->post($url('reply'), ['body' => 'Hi'])->assertForbidden();
    $denied = ['addNote'];
    $this->post($url('note'), ['body' => 'Hi'])->assertForbidden();
    $denied = ['assign'];
    $this->post($url('assign'), ['agent_id' => $admin->id])->assertForbidden();

    $denied = ['close'];
    $this->post($url('status'), ['status' => 'closed'])->assertForbidden();
    expect($ticket->fresh()->status)->toBe(TicketStatus::Open);
    $this->post($url('status'), ['status' => 'in_progress'])->assertRedirect();
    expect($ticket->fresh()->status)->toBe(TicketStatus::InProgress);
})->with(['agent', 'admin']);

it('honors host ticket policies for each ticket in a bulk action', function () {
    $locked = Ticket::factory()->create(['status' => TicketStatus::Open, 'subject' => 'Locked', 'priority' => 'low']);
    $open = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => 'low']);
    Gate::before(fn ($user, $ability, $arguments) => ($arguments[0] ?? null) instanceof Ticket
        && $arguments[0]->is($locked) && in_array($ability, ['update', 'close', 'assign', 'delete'], true) ? false : null);
    $admin = $this->createAdmin();
    $bulk = fn (string $action, mixed $value = null) => $this->actingAs($admin)
        ->post(route('escalated.admin.tickets.bulk'), ['ticket_ids' => [$locked->id, $open->id], 'action' => $action, 'value' => $value])
        ->assertRedirect();

    $bulk('priority', 'urgent');
    $bulk('assign', $admin->id);
    $bulk('status', 'closed');
    expect($locked->fresh()->only(['status', 'priority', 'assigned_to']))
        ->toBe(['status' => TicketStatus::Open, 'priority' => TicketPriority::Low, 'assigned_to' => null])
        ->and($open->fresh()->only(['status', 'priority', 'assigned_to']))
        ->toBe(['status' => TicketStatus::Closed, 'priority' => TicketPriority::Urgent, 'assigned_to' => $admin->id]);

    $bulk('delete');
    expect(Ticket::find($locked->id))->not->toBeNull()
        ->and(Ticket::find($open->id))->toBeNull();
});

it('honors host ticket policies for merges, links and side conversations', function () {
    $denied = [];
    Gate::before(function ($user, $ability) use (&$denied) {
        return in_array($ability, $denied, true) ? false : null;
    });
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);
    $target = Ticket::factory()->create();
    $url = fn (string $action) => route("escalated.admin.tickets.{$action}", $ticket->reference);
    $this->actingAs($this->createAdmin());

    $denied = ['view'];
    $this->get($url('links.index'))->assertForbidden();
    $this->get($url('side-conversations.index'))->assertForbidden();
    $denied = ['update'];
    $this->post($url('links.store'), ['target_reference' => $target->reference, 'link_type' => 'related'])->assertForbidden();
    $denied = ['reply'];
    $this->post($url('side-conversations.store'), ['subject' => 'S', 'channel' => 'internal', 'body' => 'B'])->assertForbidden();
    $denied = ['close'];
    $this->post($url('merge'), ['target_reference' => $target->reference])->assertForbidden();
    expect($ticket->fresh()->status)->toBe(TicketStatus::Open);

    $denied = [];
    $this->post($url('merge'), ['target_reference' => $target->reference])->assertRedirect();
    expect($ticket->fresh()->merged_into_id)->toBe($target->id);
});

it('changes side conversations and links only through their own ticket', function () {
    $this->actingAs($this->createAdmin());
    $ticket = Ticket::factory()->create();
    $other = Ticket::factory()->create();
    $conversation = SideConversation::create(['ticket_id' => $ticket->id, 'subject' => 'Refund', 'channel' => 'internal', 'status' => 'open']);
    $link = TicketLink::create(['parent_ticket_id' => $ticket->id, 'child_ticket_id' => Ticket::factory()->create()->id, 'link_type' => 'related']);

    $this->post(route('escalated.admin.tickets.side-conversations.reply', [$other->reference, $conversation->id]), ['body' => 'Hi'])->assertNotFound();
    $this->post(route('escalated.admin.tickets.side-conversations.close', [$other->reference, $conversation->id]))->assertNotFound();
    $this->delete(route('escalated.admin.tickets.links.destroy', [$other->reference, $link->id]))->assertNotFound();
    expect($conversation->fresh()->status)->toBe('open')->and($link->fresh())->not->toBeNull();

    $this->post(route('escalated.admin.tickets.side-conversations.close', [$ticket->reference, $conversation->id]))->assertRedirect();
    $this->delete(route('escalated.admin.tickets.links.destroy', [$ticket->reference, $link->id]))->assertRedirect();
    expect($conversation->fresh()->status)->toBe('closed')->and($link->fresh())->toBeNull();
});

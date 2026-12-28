<?php

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\InternalNoteAdded;
use Escalated\Laravel\Events\ReplyCreated;
use Escalated\Laravel\Events\TicketAssigned;
use Escalated\Laravel\Events\TicketCustomActionTriggered;
use Escalated\Laravel\Exceptions\InvalidAssigneeException;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SideConversation;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Escalated\Laravel\Policies\TicketPolicy;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\SystemTicketActions;
use Escalated\Laravel\Services\TicketActionRegistry;
use Escalated\Laravel\Support\AssignableAgents;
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

it('assigns only to staff the host ticket policy lets view the ticket', function () {
    $department = Department::factory()->create();
    $denied = $this->createAgent();
    $agent = $this->createAgent(['email' => 'allowed@example.com']);
    $department->agents()->attach([$denied->id, $agent->id]);
    Gate::before(fn ($user, $ability) => $ability === 'view' && $user->is($denied) ? false : null);
    $ticket = Ticket::factory()->create(['department_id' => null]);
    $ticket->updateQuietly(['department_id' => $department->id]);

    $this->actingAs($this->createAdmin())
        ->post(route('escalated.agent.tickets.assign', $ticket->reference), ['agent_id' => $denied->id])
        ->assertSessionHasErrors('agent_id');
    expect($ticket->fresh()->assigned_to)->toBeNull()
        ->and(array_column(AssignableAgents::for($ticket), 'id'))->not->toContain($denied->id)
        ->and(app(AssignmentService::class)->candidates($ticket)->modelKeys())->toBe([$agent->id]);

    app(AssignmentService::class)->autoAssign($ticket);
    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
});

it('asks the host ticket policy about users listed by the agent scope', function () {
    config(['escalated.authorization.agent_scope' => fn ($query) => $query->where('name', 'Scoped')]);
    $scoped = $this->createTestUser(['name' => 'Scoped']);
    Gate::policy(Ticket::class, get_class(new class
    {
        public function view($user): bool
        {
            return $user->name !== 'Scoped';
        }
    }));

    expect(fn () => app(AssignmentService::class)->assign(Ticket::factory()->create(), $scoped->id))
        ->toThrow(InvalidAssigneeException::class);
});

it('assigns to the least busy eligible agent, asking about no more agents than needed', function () {
    $department = Department::factory()->create();
    $agents = collect(range(1, 4))->map(fn ($n) => $this->createAgent(['email' => "agent{$n}@example.com"]));
    $department->agents()->attach($agents->pluck('id')->all());
    Ticket::factory()->count(2)->create(['assigned_to' => $agents[0]->id, 'status' => TicketStatus::Open]);
    $ticket = Ticket::factory()->create(['department_id' => null]);
    $ticket->updateQuietly(['department_id' => $department->id]);
    $asked = [];
    Gate::before(function ($user, $ability) use (&$asked, $agents) {
        if ($ability === 'view') {
            $asked[] = $user->getKey();

            return $user->is($agents[1]) ? false : null;
        }
    });

    app(AssignmentService::class)->autoAssign($ticket);

    expect($ticket->fresh()->assigned_to)->toBe($agents[2]->id)
        ->and(array_values(array_unique($asked)))->toBe([$agents[1]->id, $agents[2]->id]);
});

it('refuses a macro with an action the ticket policy denies and changes nothing', function (string $panel, string $ability, array $action) {
    Gate::before(fn ($user, $asked) => $asked === $ability ? false : null);
    $admin = $this->createAdmin();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => 'low', 'assigned_to' => null]);
    $value = $action['type'] === 'assign' ? $admin->id : $action['value'];
    $macro = Macro::create(['name' => 'Wrap up', 'actions' => [['type' => 'priority', 'value' => 'urgent'], ['type' => $action['type'], 'value' => $value]], 'is_shared' => true, 'created_by' => $admin->id]);

    if ($panel === 'api') {
        $this->postJson(route('escalated.api.tickets.macro', $ticket->reference), ['macro_id' => $macro->id], [
            'Authorization' => 'Bearer '.ApiToken::createToken($admin, 'Test', ['agent'])['plainTextToken'],
        ])->assertForbidden();
    } else {
        $this->actingAs($admin)
            ->post(route("escalated.{$panel}.tickets.macro", $ticket->reference), ['macro_id' => $macro->id])
            ->assertForbidden();
    }

    expect($ticket->fresh()->only(['status', 'priority', 'assigned_to']))
        ->toBe(['status' => TicketStatus::Open, 'priority' => TicketPriority::Low, 'assigned_to' => null])
        ->and($ticket->replies()->count())->toBe(0);
})->with(['agent', 'admin', 'api'])->with([
    'close' => ['close', ['type' => 'status', 'value' => 'closed']],
    'assign' => ['assign', ['type' => 'assign']],
    'reply' => ['reply', ['type' => 'reply', 'value' => 'Done']],
    'note' => ['addNote', ['type' => 'note', 'value' => 'Done']],
]);

it('applies every action of a macro the agent may take', function () {
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => 'low', 'assigned_to' => null]);
    $macro = Macro::create(['name' => 'Wrap up', 'actions' => [
        ['type' => 'priority', 'value' => 'high'],
        ['type' => 'assign', 'value' => $agent->id],
        ['type' => 'reply', 'value' => 'Done'],
        ['type' => 'note', 'value' => 'Checked'],
        ['type' => 'status', 'value' => 'closed'],
    ], 'is_shared' => true, 'created_by' => $agent->id]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.macro', $ticket->reference), ['macro_id' => $macro->id])
        ->assertRedirect();

    expect($ticket->fresh()->only(['status', 'priority', 'assigned_to']))
        ->toBe(['status' => TicketStatus::Closed, 'priority' => TicketPriority::High, 'assigned_to' => $agent->id])
        ->and($ticket->replies()->count())->toBe(2);
});

it('checks closing again when a macro reopens a closed ticket first', function () {
    Gate::before(fn ($user, $asked) => $asked === 'close' ? false : null);
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed]);
    $macro = Macro::create(['name' => 'Again', 'actions' => [
        ['type' => 'status', 'value' => 'open'], ['type' => 'status', 'value' => 'closed'],
    ], 'is_shared' => true, 'created_by' => $agent->id]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.macro', $ticket->reference), ['macro_id' => $macro->id])
        ->assertForbidden();
});

it('shows and creates ticket links only to tickets the policy lets the user view', function () {
    $this->app->bind(EscalatedUiRenderer::class, fn () => new class implements EscalatedUiRenderer
    {
        public function render(string $page, array $props = []): mixed
        {
            return response()->json($props);
        }
    });
    [$ticket, $open, $locked, $lockedParent, $unlinked] = Ticket::factory()->count(5)->create();
    $locked->update(['subject' => 'Payroll', 'guest_name' => 'Locked']);
    $lockedParent->update(['subject' => 'Payroll', 'guest_name' => 'Locked']);
    $unlinked->update(['guest_name' => 'Locked']);
    foreach ([[$ticket, $open], [$ticket, $locked], [$lockedParent, $ticket]] as [$parent, $child]) {
        TicketLink::create(['parent_ticket_id' => $parent->id, 'child_ticket_id' => $child->id, 'link_type' => 'related']);
    }
    // The policy reads a column the links endpoint does not return.
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'view' && ($arguments[0] ?? null) instanceof Ticket
        && $arguments[0]->guest_name === 'Locked' ? false : null);
    $this->actingAs($this->createAdmin());

    $this->getJson(route('escalated.admin.tickets.links.index', $ticket->reference))
        ->assertOk()
        ->assertJsonCount(1, 'links')
        ->assertJsonPath('links.0.ticket.reference', $open->reference)
        ->assertJsonMissingPath('links.0.ticket.description');
    foreach (['agent', 'admin'] as $panel) {
        $this->getJson(route("escalated.{$panel}.tickets.show", $ticket->reference))
            ->assertOk()
            ->assertJsonCount(1, 'ticket.links_as_parent')
            ->assertJsonCount(0, 'ticket.links_as_child')
            ->assertJsonCount(1, 'ticket.related_tickets')
            ->assertDontSee('Payroll');
    }

    $url = route('escalated.admin.tickets.links.store', $ticket->reference);
    $this->post($url, ['target_reference' => $unlinked->reference, 'link_type' => 'related'])->assertNotFound();
    expect(TicketLink::count())->toBe(3);
});

it('honors host denials for users listed only by the agent scope', function (string $source) {
    config(['escalated.authorization.agent_scope' => fn ($query) => $query->where('name', 'like', 'Scoped%')]);
    $denied = $this->createTestUser(['name' => 'Scoped Denied']);
    $allowed = $this->createTestUser(['name' => 'Scoped', 'email' => 'scoped@example.com']);
    $ticket = Ticket::factory()->create(['assigned_to' => null]);
    if ($source === 'Gate::before') {
        Gate::before(fn ($user, $ability) => $ability === 'view' && $user->is($denied) ? false : null);
    } else {
        Gate::policy(Ticket::class, get_class(new class extends TicketPolicy
        {
            public function before($user, string $ability): ?bool
            {
                return $user->name === 'Scoped Denied' ? false : null;
            }
        }));
    }

    expect(fn () => app(AssignmentService::class)->assign($ticket, $denied->id))->toThrow(InvalidAssigneeException::class)
        ->and(array_column(AssignableAgents::for($ticket), 'id'))->toBe([$allowed->id]);

    app(AssignmentService::class)->assign($ticket, $allowed->id);
    expect($ticket->fresh()->assigned_to)->toBe($allowed->id)
        // Being assignable gives them nothing the policy does not.
        ->and(Gate::forUser($allowed)->allows('view', $ticket))->toBeFalse();
})->with(['Gate::before', 'policy before()']);

it('works with a host that lets super admins do everything', function () {
    config(['escalated.visibility' => 'department', 'escalated.authorization.agent_scope' => fn ($query) => $query->where('name', 'Scoped')]);
    $super = $this->createTestUser(['name' => 'Super']);
    $customer = $this->createTestUser(['email' => 'customer@example.com']);
    Gate::before(fn ($user) => $user->is($super) ? true : null);
    $ticket = Ticket::factory()->create(['department_id' => Department::factory()->create()->id, 'assigned_to' => null]);
    $service = app(AssignmentService::class);

    expect($service->canTake($super, $ticket))->toBeTrue()
        ->and($service->canTake($customer, $ticket))->toBeFalse();
});

it('applies a macro that moves the ticket to a department the agent cannot see', function () {
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $agent = $this->createAgent();
    $from->agents()->attach($agent);
    $ticket = Ticket::factory()->create(['department_id' => $from->id, 'priority' => 'low']);
    $macro = Macro::create(['name' => 'Send on', 'actions' => [
        ['type' => 'department', 'value' => $to->id],
        ['type' => 'priority', 'value' => 'high'],
        ['type' => 'note', 'value' => 'Moved'],
    ], 'is_shared' => true, 'created_by' => $agent->id]);

    $this->actingAs($agent)
        ->post(route('escalated.agent.tickets.macro', $ticket->reference), ['macro_id' => $macro->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $ticket = Ticket::withoutGlobalScopes()->find($ticket->id);
    expect($ticket->only(['department_id', 'priority']))->toBe(['department_id' => $to->id, 'priority' => TicketPriority::High])
        ->and($ticket->replies()->withoutGlobalScopes()->count())->toBe(1);
});

it('refuses a macro whose assignee cannot take the ticket before changing anything', function (string $panel, bool $assignFirst) {
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $admin = $this->createAdmin();
    $old = $this->createAgent();
    $new = $this->createAgent(['email' => 'new@example.com']);
    $from->agents()->attach($old);
    $to->agents()->attach($new);
    $ticket = Ticket::factory()->create(['department_id' => null, 'priority' => 'low', 'assigned_to' => null]);
    $ticket->updateQuietly(['department_id' => $from->id]);
    $assigned = [];
    Event::listen(TicketAssigned::class, function (TicketAssigned $event) use (&$assigned) {
        $assigned[] = [$event->agentId, $event->ticket->department_id];
    });
    $apply = function (int $agentId) use ($admin, $ticket, $to, $panel, $assignFirst) {
        $move = [['type' => 'assign', 'value' => $agentId], ['type' => 'department', 'value' => $to->id]];
        $macro = Macro::create(['name' => 'Hand over', 'actions' => [
            ['type' => 'priority', 'value' => 'urgent'],
            ['type' => 'reply', 'value' => 'On it'],
            ...($assignFirst ? $move : array_reverse($move)),
        ], 'is_shared' => true, 'created_by' => $admin->id]);

        return $this->actingAs($admin)->post(route("escalated.{$panel}.tickets.macro", $ticket->reference), ['macro_id' => $macro->id]);
    };

    $apply($old->id)->assertSessionHasErrors('agent_id');
    expect($ticket->fresh()->only(['department_id', 'priority', 'assigned_to']))
        ->toBe(['department_id' => $from->id, 'priority' => TicketPriority::Low, 'assigned_to' => null])
        ->and($ticket->replies()->count())->toBe(0);

    $apply($new->id)->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['department_id', 'priority', 'assigned_to']))
        ->toBe(['department_id' => $to->id, 'priority' => TicketPriority::Urgent, 'assigned_to' => $new->id])
        ->and($assigned)->toBe([[$new->id, $to->id]]);
})->with(['agent', 'admin'])->with(['assign first' => true, 'department first' => false]);

it('leaves out links to tickets that are deleted or outside the agent\'s departments', function () {
    $this->app->bind(EscalatedUiRenderer::class, fn () => new class implements EscalatedUiRenderer
    {
        public function render(string $page, array $props = []): mixed
        {
            return response()->json($props);
        }
    });
    [$mine, $other] = Department::factory()->count(2)->create();
    $agent = $this->createAgent();
    $mine->agents()->attach($agent);
    [$ticket, $visible] = Ticket::factory()->count(2)->create(['department_id' => $mine->id]);
    $outside = Ticket::factory()->create(['department_id' => $other->id]);
    $deleted = Ticket::factory()->create(['department_id' => $mine->id]);
    foreach ([$visible, $outside, $deleted] as $child) {
        TicketLink::create(['parent_ticket_id' => $ticket->id, 'child_ticket_id' => $child->id, 'link_type' => 'related']);
    }
    $deleted->delete();
    config(['escalated.visibility' => 'department']);

    $this->actingAs($agent)->getJson(route('escalated.agent.tickets.show', $ticket->reference))
        ->assertOk()
        ->assertJsonCount(1, 'ticket.links_as_parent')
        ->assertJsonPath('ticket.links_as_parent.0.child_ticket_id', $visible->id);
    $this->actingAs($this->createAdmin())->getJson(route('escalated.admin.tickets.links.index', $ticket->reference))
        ->assertOk()
        ->assertJsonCount(2, 'links')
        ->assertJsonMissing(['ticket' => null]);
});

it('checks a macro assignee against the ticket as the actions before the assignment leave it', function (string $type, string $value) {
    [$from, $to] = Department::factory()->count(2)->create();
    $admin = $this->createAdmin();
    $agent = $this->createAgent();
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'view' && $user->is($agent)
        && ($arguments[0] ?? null) instanceof Ticket && $arguments[0]->{$type}->value === $value ? false : null);
    $ticket = Ticket::factory()->create(['department_id' => null, 'priority' => 'low', 'status' => 'open', 'assigned_to' => null]);
    $ticket->updateQuietly(['department_id' => $from->id]);
    $apply = fn (array $actions) => $this->actingAs($admin)->post(route('escalated.agent.tickets.macro', $ticket->reference), [
        'macro_id' => Macro::create(['name' => 'Hand over', 'actions' => $actions, 'is_shared' => true, 'created_by' => $admin->id])->id,
    ]);
    $assign = ['type' => 'assign', 'value' => $agent->id];
    $change = ['type' => $type, 'value' => $value];
    $move = ['type' => 'department', 'value' => $to->id];

    $apply([$assign, $change, $move])->assertSessionHasErrors('agent_id');
    expect($ticket->fresh()->only(['department_id', 'assigned_to']))->toBe(['department_id' => $from->id, 'assigned_to' => null])
        ->and($ticket->fresh()->{$type}->value)->not->toBe($value);

    // A change after the assignment is the macro author's choice.
    $apply([$assign, $move, $change])->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['department_id', 'assigned_to']))->toBe(['department_id' => $to->id, 'assigned_to' => $agent->id])
        ->and($ticket->fresh()->{$type}->value)->toBe($value);
})->with(['priority' => ['priority', 'high'], 'status' => ['status', 'in_progress']]);

it('checks a macro assignee against the tags the macro has added by then', function () {
    $admin = $this->createAdmin();
    $agent = $this->createAgent();
    $tag = Tag::factory()->create(['name' => 'Restricted']);
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'view' && $user->is($agent)
        && ($arguments[0] ?? null) instanceof Ticket && $arguments[0]->tags->contains('name', 'Restricted') ? false : null);
    $ticket = Ticket::factory()->create(['assigned_to' => null]);
    $apply = fn (array $actions) => $this->actingAs($admin)->post(route('escalated.agent.tickets.macro', $ticket->reference), [
        'macro_id' => Macro::create(['name' => 'Hand over', 'actions' => $actions, 'is_shared' => true, 'created_by' => $admin->id])->id,
    ]);
    $assign = ['type' => 'assign', 'value' => $agent->id];
    $label = ['type' => 'tags', 'value' => [$tag->id]];

    $apply([$label, $assign])->assertSessionHasErrors('agent_id');
    expect($ticket->tags()->count())->toBe(0)->and($ticket->fresh()->assigned_to)->toBeNull();

    $apply([$assign, $label])->assertSessionHasNoErrors();
    expect($ticket->tags()->count())->toBe(1)->and($ticket->fresh()->assigned_to)->toBe($agent->id);
});

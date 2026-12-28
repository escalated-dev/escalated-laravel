<?php

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Enums\RoutingStrategy;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\ChatAssigned;
use Escalated\Laravel\Events\ChatStarted;
use Escalated\Laravel\Events\TicketUpdated;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatRoutingRule;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\ChatRoutingService;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    Event::fake([ChatStarted::class, ChatAssigned::class]);
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
});

it('finds an available agent when agents are online', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    $service = app(ChatRoutingService::class);
    $found = $service->findAvailableAgent();

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($agent->id);
});

it('returns null when no agents are online', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Offline]);

    $service = app(ChatRoutingService::class);
    $found = $service->findAvailableAgent();

    expect($found)->toBeNull();
});

it('returns null when all agents are at capacity', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    ChatRoutingRule::create([
        'routing_strategy' => RoutingStrategy::RoundRobin,
        'offline_behavior' => 'ticket_fallback',
        'max_concurrent_per_agent' => 1,
        'is_active' => true,
    ]);

    // Create an active session for this agent
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    ChatSession::factory()->active($agent->id)->create(['ticket_id' => $ticket->id]);

    $service = app(ChatRoutingService::class);
    $found = $service->findAvailableAgent();

    expect($found)->toBeNull();
});

it('evaluates routing and assigns agent to session', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);

    $service = app(ChatRoutingService::class);
    $service->evaluateRouting($session);

    $session->refresh();
    expect($session->agent_id)->toBe($agent->id);
    expect($session->status)->toBe(ChatSessionStatus::Active);
});

it('does not assign when strategy is manual queue', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    ChatRoutingRule::create([
        'routing_strategy' => RoutingStrategy::ManualQueue,
        'offline_behavior' => 'queue',
        'is_active' => true,
    ]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);

    $service = app(ChatRoutingService::class);
    $service->evaluateRouting($session);

    $session->refresh();
    expect($session->agent_id)->toBeNull();
    expect($session->status)->toBe(ChatSessionStatus::Waiting);
});

it('gets correct queue position', function () {
    $ticket1 = Ticket::factory()->create(['status' => TicketStatus::Live]);
    $ticket2 = Ticket::factory()->create(['status' => TicketStatus::Live]);

    $session1 = ChatSession::factory()->waiting()->create([
        'ticket_id' => $ticket1->id,
        'started_at' => now()->subMinutes(5),
    ]);
    $session2 = ChatSession::factory()->waiting()->create([
        'ticket_id' => $ticket2->id,
        'started_at' => now(),
    ]);

    $service = app(ChatRoutingService::class);
    expect($service->getQueuePosition($session1))->toBe(1);
    expect($service->getQueuePosition($session2))->toBe(2);
});

it('gets routing rule for department', function () {
    $globalRule = ChatRoutingRule::create([
        'routing_strategy' => 'round_robin',
        'offline_behavior' => 'ticket_fallback',
        'is_active' => true,
        'position' => 0,
    ]);

    $service = app(ChatRoutingService::class);
    $rule = $service->getRoutingRule(null);

    expect($rule)->not->toBeNull();
    expect($rule->id)->toBe($globalRule->id);
});

function onlineAgent(TestUser $user): TestUser
{
    AgentProfile::forUser($user->id)->update(['chat_status' => ChatStatus::Online]);

    return $user;
}

function routableChat(array $ticket = []): ChatSession
{
    return ChatSession::factory()->waiting()->create([
        'ticket_id' => Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null, ...$ticket])->id,
    ]);
}

it('routes a chat past people who are no longer staff', function (RoutingStrategy $strategy) {
    ChatRoutingRule::create(['routing_strategy' => $strategy, 'offline_behavior' => 'queue', 'is_active' => true]);
    onlineAgent($this->createTestUser());
    $agent = onlineAgent($this->createAgent());
    $session = routableChat();

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($session->fresh()->agent_id)->toBe($agent->id)
        ->and($session->fresh()->ticket->assigned_to)->toBe($agent->id);
})->with([RoutingStrategy::RoundRobin, RoutingStrategy::LeastBusy, RoutingStrategy::SkillBased, RoutingStrategy::AutoAssign]);

it('routes a chat only to agents who can see its ticket', function () {
    config(['escalated.visibility' => 'department']);
    $department = Department::factory()->create();
    onlineAgent($this->createAgent());
    $session = routableChat(['department_id' => $department->id]);

    app(ChatRoutingService::class)->evaluateRouting($session);
    expect($session->fresh()->status)->toBe(ChatSessionStatus::Waiting)
        ->and($session->fresh()->agent_id)->toBeNull()
        ->and($session->fresh()->ticket->assigned_to)->toBeNull();

    $inside = onlineAgent($this->createAgent(['email' => 'inside@example.com']));
    $department->agents()->attach($inside);
    app(ChatRoutingService::class)->evaluateRouting($session);
    expect($session->fresh()->agent_id)->toBe($inside->id);
});

it('asks the host ticket policy before routing a chat to an agent', function () {
    $denied = onlineAgent($this->createAgent());
    Gate::before(fn ($user, $ability) => $ability === 'view' && $user->is($denied) ? false : null);
    $session = routableChat();

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Waiting);
});

it('routes to the agent who had a chat the longest ago', function () {
    $first = onlineAgent($this->createAgent());
    $second = onlineAgent($this->createAgent(['email' => 'second@example.com']));
    $ended = fn (TestUser $agent, int $minutes) => ChatSession::factory()->create([
        'ticket_id' => Ticket::factory()->create()->id, 'agent_id' => $agent->id,
        'status' => ChatSessionStatus::Ended, 'created_at' => now()->subMinutes($minutes),
    ]);
    $ended($first, 5);
    $ended($second, 50);

    expect(app(ChatRoutingService::class)->findAvailableAgent()->id)->toBe($second->id);

    $third = onlineAgent($this->createAgent(['email' => 'third@example.com']));
    expect(app(ChatRoutingService::class)->findAvailableAgent()->id)->toBe($third->id);
});

it('leaves a chat waiting when a model observer refuses to give it to the agent', function (string $model) {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null]);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);
    $model::updating(fn () => false);
    $updated = 0;
    Event::listen(TicketUpdated::class, function () use (&$updated) {
        $updated++;
    });

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($session->fresh()->only(['agent_id', 'status']))->toBe(['agent_id' => null, 'status' => ChatSessionStatus::Waiting])
        ->and($ticket->fresh()->assigned_to)->toBeNull()
        ->and($session->ticket->assigned_to)->toBeNull()
        ->and($updated)->toBe(0);
})->with(['ticket' => [Ticket::class], 'chat' => [ChatSession::class]]);

it('announces the ticket of a routed chat once both are saved', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null]);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);
    $seen = [];
    Event::listen(TicketUpdated::class, function (TicketUpdated $event) use (&$seen, $session) {
        $seen[] = [$event->ticket->assigned_to, $session->fresh()->agent_id];
    });

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($seen)->toBe([[$agent->id, $agent->id]]);
});

it('routes a chat by the ticket as it is stored now', function () {
    config(['escalated.visibility' => 'department']);
    [$old, $new] = Department::factory()->count(2)->create();
    foreach ([$old, $new] as $n => $department) {
        $agents[$n] = $this->createAgent(['email' => "agent{$n}@example.com"]);
        $department->agents()->attach($agents[$n]);
        AgentProfile::forUser($agents[$n]->id)->update(['chat_status' => ChatStatus::Online]);
    }
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'department_id' => null, 'assigned_to' => null]);
    $ticket->updateQuietly(['department_id' => $old->id]);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id])->load('ticket');
    Ticket::query()->whereKey($ticket->id)->toBase()->update(['department_id' => $new->id]);

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($session->agent_id)->toBe($agents[1]->id)
        ->and($ticket->fresh()->only(['department_id', 'assigned_to']))->toBe(['department_id' => $new->id, 'assigned_to' => $agents[1]->id]);
});

it('does not touch the ticket of a chat that is no longer waiting', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null]);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id])->load('ticket');
    ChatSession::query()->whereKey($session->id)->toBase()->update(['status' => ChatSessionStatus::Ended->value]);
    $saves = 0;
    Ticket::saving(function () use (&$saves) {
        $saves++;
    });

    app(ChatRoutingService::class)->evaluateRouting($session);

    expect($saves)->toBe(0)->and($ticket->fresh()->assigned_to)->toBeNull();
});

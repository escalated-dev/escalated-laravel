<?php

/*
 * Agents run their own live chats through the agent routes
 * (escalated.agent.chat.*). The admin routes stay as they are.
 */

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events\ChatAssigned;
use Escalated\Laravel\Events\ChatEnded;
use Escalated\Laravel\Events\ChatMessage;
use Escalated\Laravel\Events\ChatStarted;
use Escalated\Laravel\Events\ChatTransferred;
use Escalated\Laravel\Events\ChatTyping;
use Escalated\Laravel\Events\TicketUpdated;
use Escalated\Laravel\Http\Controllers\Agent\ChatController;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatRoutingRule;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\RoutePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    Event::fake([
        ChatStarted::class,
        ChatAssigned::class,
        ChatEnded::class,
        ChatMessage::class,
        ChatTyping::class,
        ChatTransferred::class,
    ]);
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
});

function liveChat(array $session = [], array $ticket = []): ChatSession
{
    $ticket = Ticket::factory()->create(array_merge([
        'status' => TicketStatus::Live,
        'channel' => 'chat',
        'guest_name' => 'Visitor Vera',
        'guest_email' => 'vera@example.com',
    ], $ticket));

    return ChatSession::factory()->create(array_merge([
        'ticket_id' => $ticket->id,
        'status' => ChatSessionStatus::Waiting,
        'started_at' => now(),
    ], $session));
}

it('registers agent chat routes that need a permission while roles are enforced', function () {
    foreach (['active', 'queue', 'accept', 'end', 'transfer', 'message', 'typing'] as $action) {
        expect(RoutePermissions::isMapped("escalated.agent.chat.{$action}"))->toBeTrue();
    }
});

it('keeps the admin chat routes closed to agents', function () {
    $agent = $this->createAgent();
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)->postJson("/support/admin/chat/{$session->id}/end")->assertForbidden();
});

it('lets an agent accept a waiting chat', function () {
    $agent = $this->createAgent();
    $session = liveChat();

    $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.accept', $session))
        ->assertOk();

    $session->refresh();
    expect($session->status)->toBe(ChatSessionStatus::Active)
        ->and((string) $session->agent_id)->toBe((string) $agent->id)
        ->and((string) $session->ticket->assigned_to)->toBe((string) $agent->id);
});

it('refuses to accept a chat that is not waiting', function () {
    $agent = $this->createAgent();
    $other = $this->createAgent(['email' => 'other@example.com']);
    $session = liveChat(['agent_id' => $other->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.accept', $session))
        ->assertStatus(422);
});

it('lets the assigned agent send a message as themselves', function () {
    $agent = $this->createAgent(['name' => 'Agent Ada']);
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $response = $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.message', $session), ['body' => 'Hi, how can I help?'])
        ->assertOk();

    $reply = Reply::find($response->json('reply_id'));
    expect($reply->body)->toBe('Hi, how can I help?')
        ->and((string) $reply->author_id)->toBe((string) $agent->id)
        ->and($reply->is_internal_note)->toBeFalse();

    Event::assertDispatched(ChatMessage::class, fn (ChatMessage $event) => $event->isAgent
        && $event->broadcastWith()['author'] === 'Agent Ada');
});

it('keeps a note written in the chat composer off the chat', function () {
    $agent = $this->createAgent();
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $response = $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.message', $session), ['body' => 'Check the refund log', 'is_internal_note' => true])
        ->assertOk();

    expect(Reply::find($response->json('reply_id'))->is_internal_note)->toBeTrue();
    Event::assertNotDispatched(ChatMessage::class);
});

it('names the agent who is typing', function () {
    $agent = $this->createAgent(['name' => 'Agent Ada']);
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)->postJson(route('escalated.agent.chat.typing', $session))->assertOk();

    Event::assertDispatched(ChatTyping::class, fn (ChatTyping $event) => $event->broadcastWith() === [
        'is_agent' => true,
        'user_name' => 'Agent Ada',
    ]);
    expect($session->fresh()->agent_typing_at)->not->toBeNull();
});

it('lets the assigned agent end the chat', function () {
    $agent = $this->createAgent();
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)->postJson(route('escalated.agent.chat.end', $session))->assertOk();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Ended)
        ->and($session->ticket->fresh()->status)->toBe(TicketStatus::Closed);
    Event::assertDispatched(ChatEnded::class, fn (ChatEnded $event) => $event->endedBy === 'agent');
});

it('lets the assigned agent transfer the chat to another agent', function () {
    $agent = $this->createAgent();
    $colleague = $this->createAgent(['email' => 'colleague@example.com']);
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.transfer', $session), ['agent_id' => $colleague->id])
        ->assertOk();

    expect((string) $session->fresh()->agent_id)->toBe((string) $colleague->id);
});

it('transfers only to staff', function () {
    $agent = $this->createAgent();
    $customer = $this->createTestUser(['email' => 'customer@example.com']);
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.transfer', $session), ['agent_id' => $customer->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('agent_id');

    expect((string) $session->fresh()->agent_id)->toBe((string) $agent->id);
});

it('keeps another agent out of a chat that is not theirs', function (string $action, array $body) {
    $owner = $this->createAgent();
    $other = $this->createAgent(['email' => 'other@example.com']);
    $colleague = $this->createAgent(['email' => 'colleague@example.com']);
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active]);
    if ($action === 'transfer') {
        $body = ['agent_id' => $colleague->id];
    }

    $this->actingAs($other)
        ->postJson(route("escalated.agent.chat.{$action}", $session), $body)
        ->assertForbidden();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Active)
        ->and((string) $session->fresh()->agent_id)->toBe((string) $owner->id);
})->with([
    'end' => ['end', []],
    'transfer' => ['transfer', []],
    'message' => ['message', ['body' => 'Hello']],
    'typing' => ['typing', []],
]);

it('lets an admin act on any chat through the agent routes', function () {
    $owner = $this->createAgent();
    $admin = $this->createAdmin();
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active]);

    $this->actingAs($admin)
        ->postJson(route('escalated.agent.chat.message', $session), ['body' => 'Stepping in'])
        ->assertOk();
    $this->actingAs($admin)->postJson(route('escalated.agent.chat.end', $session))->assertOk();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Ended);
});

it('refuses messages on an ended chat', function () {
    $agent = $this->createAgent();
    $session = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Ended, 'ended_at' => now()]);

    $this->actingAs($agent)
        ->postJson(route('escalated.agent.chat.message', $session), ['body' => 'Hello?'])
        ->assertStatus(422);
});

it('lists the agent\'s own active chats and the queue', function () {
    $agent = $this->createAgent();
    $other = $this->createAgent(['email' => 'other@example.com']);
    $mine = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);
    liveChat(['agent_id' => $other->id, 'status' => ChatSessionStatus::Active]);
    $waiting = liveChat([], ['guest_name' => 'Waiting Walt', 'description' => 'Where is my order?']);

    $active = $this->actingAs($agent)->getJson(route('escalated.agent.chat.active'))->assertOk()->json('sessions');
    expect($active)->toHaveCount(1)
        ->and($active[0]['id'])->toBe($mine->id)
        ->and($active[0]['ticket_reference'])->toBe($mine->ticket->reference)
        ->and($active[0]['customer_name'])->toBe('Visitor Vera');

    $queue = $this->actingAs($agent)->getJson(route('escalated.agent.chat.queue'))->assertOk()->json('sessions');
    expect($queue)->toHaveCount(1)
        ->and($queue[0]['id'])->toBe($waiting->id)
        ->and($queue[0]['customer_name'])->toBe('Waiting Walt')
        ->and($queue[0]['first_message'])->toBe('Where is my order?');
});

function sharedEscalatedProps($test, $user): array
{
    $shared = $test->actingAs($user)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
        ->get(route('escalated.agent.tickets.index'))
        ->assertOk()
        ->json('props.escalated');
    $test->flushHeaders();

    return $shared;
}

it('shares chat_enabled, the agent\'s active chats and the queue while live chat is on', function () {
    EscalatedSettings::set('chat_enabled', '1');
    $agent = $this->createAgent();
    $mine = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);
    $waiting = liveChat();

    $shared = sharedEscalatedProps($this, $agent);

    expect($shared['chat_enabled'])->toBeTrue()
        ->and(collect($shared['active_chats'])->pluck('id')->all())->toBe([$mine->id])
        ->and(collect($shared['chat_queue'])->pluck('id')->all())->toBe([$waiting->id])
        ->and($shared['active_chats'][0])->toHaveKeys(['ticket_reference', 'customer_name', 'last_message', 'last_message_at']);
});

it('shares no chats while live chat is off', function () {
    EscalatedSettings::set('chat_enabled', '0');
    $agent = $this->createAgent();
    liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);

    $shared = sharedEscalatedProps($this, $agent);

    expect($shared['chat_enabled'])->toBeFalse()
        ->and($shared)->not->toHaveKey('active_chats')
        ->and($shared)->not->toHaveKey('chat_queue');
});

it('filters the agent ticket list to chats in progress', function () {
    $agent = $this->createAgent();
    $chat = liveChat(['agent_id' => $agent->id, 'status' => ChatSessionStatus::Active]);
    Ticket::factory()->create(['status' => TicketStatus::Open]);

    $tickets = $this->actingAs($agent)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => ''])
        ->get(route('escalated.agent.tickets.index', ['live_chat' => 1]))
        ->assertOk()
        ->json('props.tickets.data');

    expect(collect($tickets)->pluck('id')->all())->toBe([$chat->ticket_id]);
});

it('gives a waiting chat to one agent when two accept it together', function () {
    $first = $this->createAgent();
    $second = $this->createAgent(['email' => 'second@example.com']);
    $session = liveChat();
    // Loaded while the chat was still waiting, as a concurrent request would.
    $stale = ChatSession::find($session->id);
    $stale->load('ticket');

    $this->actingAs($first)->postJson(route('escalated.agent.chat.accept', $session))->assertOk();

    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => $second);
    $response = app(ChatController::class)->accept($stale, $request);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $session->fresh()->agent_id)->toBe((string) $first->id)
        ->and((string) $session->ticket->fresh()->assigned_to)->toBe((string) $first->id);
    Event::assertDispatchedTimes(ChatAssigned::class, 1);
});

it('checks a transfer target against the department the chat moves to', function (string $panel) {
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $owner = $this->createAdmin();
    $old = $this->createAgent();
    $new = $this->createAgent(['email' => 'new@example.com']);
    $from->agents()->attach($old);
    $to->agents()->attach($new);
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active], ['department_id' => $from->id, 'assigned_to' => $owner->id]);
    $url = route("escalated.{$panel}.chat.transfer", $session);
    $this->actingAs($owner);

    $this->postJson($url, ['agent_id' => $old->id, 'department_id' => $to->id])
        ->assertStatus(422)->assertJsonValidationErrors('agent_id');
    expect($session->fresh()->agent_id)->toBe($owner->id)
        ->and($session->fresh()->ticket->only(['department_id', 'assigned_to']))->toBe(['department_id' => $from->id, 'assigned_to' => $owner->id]);

    $this->postJson($url, ['agent_id' => $new->id, 'department_id' => $to->id])->assertOk();
    expect($session->fresh()->agent_id)->toBe($new->id)
        ->and($session->fresh()->ticket->only(['department_id', 'assigned_to']))->toBe(['department_id' => $to->id, 'assigned_to' => $new->id]);
})->with(['agent', 'admin']);

it('routes a chat an agent moves to a department they cannot see', function () {
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $owner = $this->createAgent();
    $new = $this->createAgent(['email' => 'new@example.com']);
    $from->agents()->attach($owner);
    $to->agents()->attach($new);
    AgentProfile::forUser($owner->id)->update(['chat_status' => ChatStatus::Online]);
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active], ['department_id' => $from->id, 'assigned_to' => $owner->id]);
    $url = route('escalated.agent.chat.transfer', $session);

    $this->actingAs($owner)->postJson($url, ['department_id' => $to->id])->assertOk();
    expect($session->fresh()->status)->toBe(ChatSessionStatus::Waiting)
        ->and($session->fresh()->agent_id)->toBeNull();

    AgentProfile::forUser($new->id)->update(['chat_status' => ChatStatus::Online]);
    $session->fresh()->update(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active]);
    Ticket::withoutGlobalScopes()->whereKey($session->ticket_id)->update(['department_id' => $from->id]);
    $this->postJson($url, ['department_id' => $to->id])->assertOk();
    expect($session->fresh()->agent_id)->toBe($new->id)
        ->and(Ticket::withoutGlobalScopes()->find($session->ticket_id)->assigned_to)->toBe($new->id);
});

it('asks the note policy for chat notes and the reply policy for messages', function (string $panel) {
    $denied = null;
    Gate::before(function ($user, $ability) use (&$denied) {
        return $ability === $denied ? false : null;
    });
    $admin = $this->createAdmin();
    $session = liveChat(['agent_id' => $admin->id, 'status' => ChatSessionStatus::Active]);
    $url = route("escalated.{$panel}.chat.message", $session);
    $refused = $panel === 'agent' ? 404 : 403;
    $this->actingAs($admin);

    $denied = 'addNote';
    $this->postJson($url, ['body' => 'Note', 'is_internal_note' => true])->assertStatus($refused);
    $this->postJson($url, ['body' => 'Hi'])->assertOk();

    $denied = 'reply';
    $this->postJson($url, ['body' => 'Note', 'is_internal_note' => true])->assertOk();
    $this->postJson($url, ['body' => 'Hi'])->assertStatus($refused);

    expect(Reply::where('is_internal_note', true)->count())->toBe(1)
        ->and(Reply::where('is_internal_note', false)->count())->toBe(1);
})->with(['agent', 'admin']);

it('lets only staff who can see the ticket accept its chat', function (string $panel) {
    $admin = $this->createAdmin();
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);
    $session = liveChat([], ['assigned_to' => null]);

    $this->actingAs($admin)
        ->postJson(route("escalated.{$panel}.chat.accept", $session))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only staff who can see the ticket can accept this chat.');

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Waiting)
        ->and($session->fresh()->agent_id)->toBeNull()
        ->and($session->fresh()->ticket->assigned_to)->toBeNull();
    Event::assertNotDispatched(ChatAssigned::class);
})->with(['agent', 'admin']);

it('announces a transfer once, after the department and the agent are both saved', function () {
    [$from, $to] = Department::factory()->count(2)->create();
    $owner = $this->createAdmin();
    $new = $this->createAgent();
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active], ['department_id' => $from->id, 'assigned_to' => $owner->id]);
    $level = Escalated::db()->transactionLevel();
    $seen = [];
    Event::listen(TicketUpdated::class, function (TicketUpdated $event) use (&$seen, $session) {
        $seen[] = [$event->ticket->department_id, $event->ticket->assigned_to, $session->fresh()->agent_id, Escalated::db()->transactionLevel()];
    });

    $this->actingAs($owner)
        ->postJson(route('escalated.agent.chat.transfer', $session), ['agent_id' => $new->id, 'department_id' => $to->id])
        ->assertOk();
    expect($seen)->toBe([[$to->id, $new->id, $new->id, $level]]);

    $seen = [];
    $this->postJson(route('escalated.agent.chat.transfer', $session), ['department_id' => $from->id])->assertOk();
    expect($seen)->toBe([[$from->id, null, null, $level]]);
});

it('changes nothing when a transfer cannot be saved', function () {
    [$from, $to] = Department::factory()->count(2)->create();
    $owner = $this->createAdmin();
    $new = $this->createAgent();
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active], ['department_id' => $from->id, 'assigned_to' => $owner->id]);
    ChatSession::updating(fn () => throw new RuntimeException('Write failed.'));

    $this->actingAs($owner)
        ->postJson(route('escalated.agent.chat.transfer', $session), ['agent_id' => $new->id, 'department_id' => $to->id])
        ->assertServerError();

    expect($session->fresh()->agent_id)->toBe($owner->id)
        ->and($session->fresh()->ticket->only(['department_id', 'assigned_to']))->toBe(['department_id' => $from->id, 'assigned_to' => $owner->id]);
    Event::assertNotDispatched(ChatTransferred::class);
});

it('counts every chat of the agents a transferred chat may go to', function (string $strategy, int $limit) {
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $owner = $this->createAgent();
    $busy = $this->createAgent(['email' => 'busy@example.com']);
    $free = $this->createAgent(['email' => 'free@example.com']);
    $from->agents()->attach($owner);
    $to->agents()->attach([$busy->id, $free->id]);
    foreach ([$busy, $free] as $agent) {
        AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);
    }
    ChatRoutingRule::create(['routing_strategy' => $strategy, 'offline_behavior' => 'queue', 'max_concurrent_per_agent' => $limit, 'is_active' => true]);
    liveChat(['agent_id' => $busy->id, 'status' => ChatSessionStatus::Active], ['department_id' => $to->id]);
    $session = liveChat(['agent_id' => $owner->id, 'status' => ChatSessionStatus::Active], ['department_id' => $from->id]);

    $this->actingAs($owner)
        ->postJson(route('escalated.agent.chat.transfer', $session), ['department_id' => $to->id])
        ->assertOk();

    expect(ChatSession::withoutGlobalScopes()->find($session->id)->agent_id)->toBe($free->id);
})->with([
    'at the limit' => ['auto_assign', 1],
    'least busy' => ['least_busy', 5],
    'last chat' => ['round_robin', 5],
]);

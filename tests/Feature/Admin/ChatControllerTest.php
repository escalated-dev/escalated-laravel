<?php

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\ChatAssigned;
use Escalated\Laravel\Events\ChatEnded;
use Escalated\Laravel\Events\ChatMessage;
use Escalated\Laravel\Events\ChatStarted;
use Escalated\Laravel\Events\ChatTransferred;
use Escalated\Laravel\Events\ChatTyping;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\ChatSessionService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Event::fake([
        ChatStarted::class,
        ChatAssigned::class,
        ChatEnded::class,
        ChatMessage::class,
        ChatTyping::class,
        ChatTransferred::class,
    ]);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin ?? false);
    Gate::define('escalated-agent', fn ($user) => $user->is_agent ?? false);
});

it('lists active chats for current agent', function () {
    $admin = $this->createAdmin(['is_agent' => true]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    ChatSession::factory()->active($admin->id)->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->getJson('/support/admin/chat/active');
    $response->assertOk();
    $response->assertJsonCount(1, 'sessions');
});

it('lists waiting chats in queue', function () {
    $admin = $this->createAdmin(['is_agent' => true]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->getJson('/support/admin/chat/queue');
    $response->assertOk();
    $response->assertJsonCount(1, 'sessions');
});

it('accepts a chat from the queue', function () {
    $admin = $this->createAdmin(['is_agent' => true]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->postJson("/support/admin/chat/{$session->id}/accept");
    $response->assertOk();

    $session->refresh();
    expect($session->status)->toBe(ChatSessionStatus::Active);
    expect($session->agent_id)->toBe($admin->id);
});

it('ends a chat session', function () {
    $admin = $this->createAdmin(['is_agent' => true]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active($admin->id)->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->postJson("/support/admin/chat/{$session->id}/end");
    $response->assertOk();

    $session->refresh();
    expect($session->status)->toBe(ChatSessionStatus::Ended);
});

it('transfers a chat to another agent', function () {
    $admin = $this->createAdmin(['is_agent' => true]);
    $agent2 = $this->createAgent(['email' => 'agent2@example.com']);

    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Live,
        'channel' => 'chat',
        'assigned_to' => $admin->id,
    ]);
    $session = ChatSession::factory()->active($admin->id)->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->postJson("/support/admin/chat/{$session->id}/transfer", [
        'agent_id' => $agent2->id,
    ]);
    $response->assertOk();

    $session->refresh();
    expect($session->agent_id)->toBe($agent2->id);
});

it('sends a message in a chat session', function () {
    $admin = $this->createAdmin(['is_agent' => true]);

    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active($admin->id)->create(['ticket_id' => $ticket->id]);

    $response = $this->actingAs($admin)->postJson("/support/admin/chat/{$session->id}/message", [
        'body' => 'Hello from agent!',
    ]);
    $response->assertOk();
    $response->assertJsonStructure(['message', 'reply_id']);
});

it('updates agent chat status', function () {
    $admin = $this->createAdmin(['is_agent' => true]);
    AgentProfile::forUser($admin->id);

    $response = $this->actingAs($admin)->postJson('/support/admin/chat/status', [
        'status' => 'online',
    ]);
    $response->assertOk();

    $profile = AgentProfile::where('user_id', $admin->id)->first();
    expect($profile->chat_status)->toBe(ChatStatus::Online);
});

it('transfers a chat only to staff', function () {
    $customer = $this->createTestUser();
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat', 'assigned_to' => null]);
    $session = ChatSession::factory()->create(['ticket_id' => $ticket->id, 'status' => ChatSessionStatus::Waiting, 'started_at' => now()]);

    $this->actingAs($this->createAdmin())
        ->postJson(route('escalated.admin.chat.transfer', $session), ['agent_id' => $customer->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('agent_id');

    expect($ticket->fresh()->assigned_to)->toBeNull();
});

it('does not transfer a chat that has ended', function () {
    $admin = $this->createAdmin(['is_agent' => true]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Resolved, 'channel' => 'chat']);
    $session = ChatSession::factory()->create(['ticket_id' => $ticket->id, 'status' => ChatSessionStatus::Ended]);

    $this->actingAs($admin)->postJson("/support/admin/chat/{$session->id}/transfer", ['agent_id' => $admin->id])
        ->assertUnprocessable()->assertJsonPath('message', 'Chat has ended.');

    Event::assertNotDispatched(ChatTransferred::class);
});

it('does not transfer a chat that ends after it was read', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $stale = ChatSession::factory()->waiting()->create(['ticket_id' => $ticket->id]);
    ChatSession::findOrFail($stale->id)->update(['status' => ChatSessionStatus::Ended]);

    expect(fn () => app(ChatSessionService::class)->transferChat($stale, null, Department::factory()->create()->id))
        ->toThrow(ValidationException::class, 'Chat has ended.')
        ->and($stale->fresh()->status)->toBe(ChatSessionStatus::Ended);
    Event::assertNotDispatched(ChatTransferred::class);
});

<?php

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\ChatAssigned;
use Escalated\Laravel\Events\ChatEnded;
use Escalated\Laravel\Events\ChatMessage;
use Escalated\Laravel\Events\ChatStarted;
use Escalated\Laravel\Events\ChatTyping;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\ChatSessionService;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Event::fake([
        ChatStarted::class,
        ChatAssigned::class,
        ChatEnded::class,
        ChatMessage::class,
        ChatTyping::class,
    ]);
    EscalatedSettings::set('chat_enabled', '1');
});

it('checks chat availability', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    $response = $this->getJson('/support/widget/chat/availability');
    $response->assertOk();
    $response->assertJson(['available' => true]);
});

it('returns unavailable when chat is disabled', function () {
    EscalatedSettings::set('chat_enabled', '0');

    $response = $this->getJson('/support/widget/chat/availability');
    $response->assertOk();
    $response->assertJson(['available' => false]);
});

it('starts a new chat session', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => ChatStatus::Online]);

    $response = $this->postJson('/support/widget/chat/start', [
        ...$this->guestProof('john@example.com', 'chat'),
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'subject' => 'Need help',
        'message' => 'Hello',
    ]);

    $response->assertCreated();
    $response->assertJsonStructure(['session_id', 'ticket_reference', 'status']);

    $ticket = Ticket::latest('id')->first();
    expect($ticket->status)->toBe(TicketStatus::Live);
});

it('sends a customer message', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/message", [
        'body' => 'Hello from customer!',
    ]);

    $response->assertOk();
    $response->assertJsonStructure(['message', 'reply_id']);
});

it('rejects message on ended chat', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed, 'channel' => 'chat']);
    $session = ChatSession::factory()->ended()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/message", [
        'body' => 'Hello',
    ]);

    $response->assertStatus(422);
});

it('customer ends a chat', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/end");
    $response->assertOk();

    $session->refresh();
    expect($session->status)->toBe(ChatSessionStatus::Ended);
});

it('rates a completed chat', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed, 'channel' => 'chat']);
    $session = ChatSession::factory()->ended()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/rate", [
        'rating' => 5,
        'comment' => 'Great help!',
    ]);

    $response->assertOk();

    $session->refresh();
    expect($session->rating)->toBe(5);
    expect($session->rating_comment)->toBe('Great help!');
});

it('rejects rating on active chat', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/rate", [
        'rating' => 5,
    ]);

    $response->assertStatus(422);
});

it('sends customer typing indicator', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Live, 'channel' => 'chat']);
    $session = ChatSession::factory()->active()->create(['ticket_id' => $ticket->id]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $response = $this->postJson("/support/widget/chat/{$token}/typing");
    $response->assertOk();

    $session->refresh();
    expect($session->customer_typing_at)->not->toBeNull();
});

it('keeps the first rating of a chat', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed, 'channel' => 'chat']);
    $session = ChatSession::factory()->ended()->create(['ticket_id' => $ticket->id, 'rating' => null]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    $this->postJson("/support/widget/chat/{$token}/rate", ['rating' => 2, 'comment' => 'Slow'])->assertOk();
    $this->postJson("/support/widget/chat/{$token}/rate", ['rating' => 5])->assertUnprocessable();
    app(ChatSessionService::class)->rateChat($session, 4);

    expect($session->fresh()->only(['rating', 'rating_comment']))->toBe(['rating' => 2, 'rating_comment' => 'Slow']);
});

it('refuses a chat in a department the widget does not offer', function () {
    [$offered, $other] = Department::factory()->count(2)->create();
    EscalatedSettings::set('widget_departments', (string) $offered->id);
    $data = ['name' => 'Guest', 'email' => 'guest@example.com', 'message' => 'Hello'];

    $this->postJson('/support/widget/chat/start', $data + ['department_id' => $other->id])->assertJsonValidationErrors('department_id');
    $this->postJson('/support/widget/chat/start', $data + ['department_id' => $offered->id] + $this->guestProof('guest@example.com', 'chat'))
        ->assertCreated();
});

it('refuses a rating when another request rated the chat first', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed, 'channel' => 'chat']);
    $session = ChatSession::factory()->ended()->create(['ticket_id' => $ticket->id, 'rating' => null]);
    $token = $this->guestToken($ticket, 'chat');
    $session->update(['customer_session_id' => hash('sha256', $token)]);

    // The other rating lands after this request has read the session.
    ChatSession::retrieved(fn (ChatSession $read) => ChatSession::whereKey($read->getKey())->whereNull('rating')->update(['rating' => 2]));

    $this->postJson("/support/widget/chat/{$token}/rate", ['rating' => 5])
        ->assertUnprocessable()->assertJsonPath('message', 'This chat has already been rated.');

    expect($session->fresh()->rating)->toBe(2);
});

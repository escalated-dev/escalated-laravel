<?php

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\OfflineBehavior;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\ChatRoutingRule;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Services\ChatSessionService;
use Escalated\Laravel\Services\CustomerPresenceTracker;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/*
 * A live chat mutes ticket email while it is live. When an unanswered chat
 * becomes an ordinary ticket, the visitor gets the new-ticket email they
 * never received, and later replies reach them by email.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();
    config(['escalated.notifications.channels' => ['mail', 'database']]);
});

function waitingChat(array $ticket = [], int $minutesAgo = 20): ChatSession
{
    $ticket = Ticket::factory()->create($ticket + [
        'status' => TicketStatus::Live, 'channel' => 'chat',
        'guest_name' => 'Gina', 'guest_email' => 'gina@example.com', 'guest_token' => str_repeat('g', 64),
    ]);

    return ChatSession::factory()->waiting()->create([
        'ticket_id' => $ticket->id, 'started_at' => now()->subMinutes($minutesAgo),
    ]);
}

function mailedToGuest(): Closure
{
    return fn ($notification, array $channels, AnonymousNotifiable $notifiable) => ($notifiable->routes['mail'] ?? null) === 'gina@example.com'
        && $channels === ['mail'];
}

it('mails the guest the new-ticket email once when an unanswered chat becomes a ticket', function () {
    $session = waitingChat();
    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);

    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();
    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Ended)
        ->and($session->ticket->fresh()->status)->toBe(TicketStatus::Open);
    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 1);
    Notification::assertSentOnDemand(NewTicketNotification::class, mailedToGuest());

    $session->ticket->fresh()->addReply($this->createAgent(), 'Sorry we missed you.');
    Notification::assertSentOnDemand(TicketReplyNotification::class, mailedToGuest());
});

it('mails a signed-in requester only, without a second in-app notification', function () {
    $customer = $this->createTestUser();
    $session = waitingChat(['requester_type' => $customer->getMorphClass(), 'requester_id' => $customer->getKey(),
        'guest_name' => null, 'guest_email' => null, 'guest_token' => null]);

    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();

    Notification::assertSentToTimes($customer, NewTicketNotification::class, 2);
    Notification::assertSentTo($customer, NewTicketNotification::class, fn ($n, array $channels) => $channels === ['database']);
    Notification::assertSentTo($customer, NewTicketNotification::class, fn ($n, array $channels) => $channels === ['mail']);
});

it('sends no new-ticket email when a chat ends or is resolved', function (TicketStatus $status) {
    $session = waitingChat(minutesAgo: 1);

    $session->ticket->update(['status' => $status]);

    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
})->with([TicketStatus::Closed, TicketStatus::Resolved]);

it('sends no new-ticket email when a chat is ended normally', function () {
    $session = waitingChat(minutesAgo: 1);

    app(ChatSessionService::class)->endChat($session);

    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
});

it('mails the guest when an agent moves a live chat to an open ticket', function () {
    $session = waitingChat(minutesAgo: 1);

    $session->ticket->update(['status' => TicketStatus::Open]);

    Notification::assertSentOnDemand(NewTicketNotification::class, mailedToGuest());
});

it('keeps a queued chat waiting while the visitor is still there', function () {
    ChatRoutingRule::create(['offline_behavior' => OfflineBehavior::Queue]);
    $customer = $this->createTestUser();
    $session = waitingChat(['requester_type' => $customer->getMorphClass(), 'requester_id' => $customer->getKey()]);
    app(CustomerPresenceTracker::class)->seeTicketCustomer($session->ticket);

    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Waiting)
        ->and($session->ticket->fresh()->status)->toBe(TicketStatus::Live);
    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
});

it('turns a queued chat into a ticket once the visitor has left', function () {
    ChatRoutingRule::create(['offline_behavior' => OfflineBehavior::Queue]);
    $customer = $this->createTestUser();
    $session = waitingChat(['requester_type' => $customer->getMorphClass(), 'requester_id' => $customer->getKey()]);
    app(CustomerPresenceTracker::class)->seeTicketCustomer($session->ticket);

    $this->travel(11)->minutes();
    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();

    expect($session->fresh()->status)->toBe(ChatSessionStatus::Ended)
        ->and($session->ticket->fresh()->status)->toBe(TicketStatus::Open);
    Notification::assertSentOnDemand(NewTicketNotification::class, mailedToGuest());

    $session->ticket->fresh()->addReply($this->createAgent(), 'Following up by email.');
    Notification::assertSentOnDemand(TicketReplyNotification::class, mailedToGuest());
});

it('turns a queued chat into a ticket when the visitor was never seen', function () {
    ChatRoutingRule::create(['offline_behavior' => OfflineBehavior::Queue]);
    $session = waitingChat();

    $this->artisan('escalated:cleanup-abandoned-chats')->assertSuccessful();

    expect($session->ticket->fresh()->status)->toBe(TicketStatus::Open);
    Notification::assertSentOnDemand(NewTicketNotification::class, mailedToGuest());
});

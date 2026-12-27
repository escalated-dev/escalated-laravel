<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\MentionNotification;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Notifications\TicketStatusChangedNotification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();
    config(['escalated.notifications.channels' => ['mail', 'database']]);
});

it('keeps live chat openings in the app for both requester and assignee', function () {
    $customer = $this->createTestUser();
    $agent = $this->createAgent();
    Ticket::factory()->create([
        'requester_type' => $customer->getMorphClass(),
        'requester_id' => $customer->getKey(),
        'assigned_to' => $agent->getKey(),
        'status' => TicketStatus::Live,
        'channel' => 'chat',
    ]);

    Notification::assertSentTo([$customer, $agent], NewTicketNotification::class,
        fn ($notification, array $channels) => $channels === ['database']);
});

it('keeps live chat lines in the app and resumes mail after the chat', function () {
    $customer = $this->createTestUser();
    $agent = $this->createAgent();
    $follower = $this->createAgent(['email' => 'follower@example.test']);
    $ticket = Ticket::factory()->create([
        'requester_type' => $customer->getMorphClass(),
        'requester_id' => $customer->getKey(),
        'assigned_to' => $agent->getKey(),
        'status' => TicketStatus::Live,
        'channel' => 'chat',
    ]);
    $ticket->follow($follower->getKey());

    $inApp = fn ($notification, array $channels) => $channels === ['database'];
    $ticket->addReply($customer, 'Hello');
    Notification::assertSentTo([$agent, $follower], TicketReplyNotification::class, $inApp);
    $ticket->addReply($agent, 'How can I help?');
    Notification::assertSentTo($customer, TicketReplyNotification::class, $inApp);
    Notification::assertSentToTimes($follower, TicketReplyNotification::class, 1);

    $ticket->update(['status' => TicketStatus::Closed, 'chat_ended_at' => now()]);
    Notification::fake();
    $ticket->addReply($agent, 'Following up');
    Notification::assertSentTo([$customer, $follower], TicketReplyNotification::class,
        fn ($notification, array $channels) => in_array('mail', $channels, true));
});

it('does not send a guest a new ticket email for a live chat', function () {
    Ticket::factory()->create([
        'guest_name' => 'Visitor',
        'guest_email' => 'visitor@example.test',
        'guest_token' => str_repeat('a', 64),
        'status' => TicketStatus::Live,
        'channel' => 'chat',
    ]);

    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
});

it('routes mail by requester identity even when the requester is also staff', function () {
    config(['escalated.routes.prefix' => 'help']);
    $requester = $this->createAgent(['email' => 'requester@example.test']);
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create([
        'requester_type' => $requester->getMorphClass(),
        'requester_id' => $requester->getKey(),
        'assigned_to' => $agent->getKey(),
    ]);
    $reply = $ticket->addReply($requester, 'Hello');

    foreach ([
        new NewTicketNotification($ticket),
        new TicketReplyNotification($reply),
        new TicketStatusChangedNotification($ticket, TicketStatus::Open, TicketStatus::Closed),
    ] as $notification) {
        expect($notification->toMail($requester)->viewData['url'])->toBe(url('help/'.$ticket->reference))
            ->and($notification->toMail($agent)->viewData['url'])->toBe(url('help/agent/tickets/'.$ticket->reference));
    }
});

it('links staff mentions to the agent ticket under the configured prefix', function () {
    config(['escalated.routes.prefix' => 'desk']);
    $ticket = Ticket::factory()->create();
    $reply = $ticket->addReply($this->createAgent(['email' => 'author@example.test']), 'Please review this.');

    expect((new MentionNotification($reply))->toMail($this->createAgent())->actionUrl)
        ->toBe(url('desk/agent/tickets/'.$ticket->reference));
});

it('stops notifying a follower and an assignee who are no longer staff', function () {
    $customer = $this->createTestUser();
    $assignee = $this->createAgent();
    $follower = $this->createAgent(['email' => 'follower@example.test']);
    $other = $this->createAgent(['email' => 'other@example.test']);
    $ticket = Ticket::factory()->create([
        'requester_type' => $customer->getMorphClass(),
        'requester_id' => $customer->getKey(),
        'assigned_to' => $assignee->getKey(),
    ]);
    $ticket->follow($follower->getKey());
    $ticket->follow($other->getKey());

    $assignee->update(['is_agent' => false]);
    $follower->update(['is_agent' => false]);
    Notification::fake();

    $ticket = $ticket->fresh();
    $ticket->addReply($customer, 'Hello');
    $ticket->transitionTo(TicketStatus::InProgress);

    Notification::assertNothingSentTo($assignee);
    Notification::assertNothingSentTo($follower);
    Notification::assertSentTo($other, TicketReplyNotification::class);
    Notification::assertSentTo($other, TicketStatusChangedNotification::class);
    Notification::assertSentTo($customer, TicketStatusChangedNotification::class);
});

it('notifies followers listed by the host agent scope', function () {
    Gate::define('escalated-agent', fn ($user) => false);
    config(['escalated.authorization.agent_scope' => fn ($query) => $query->where('is_agent', true)]);
    $follower = $this->createAgent();
    $ticket = Ticket::factory()->create();
    $ticket->follow($follower->getKey());

    $ticket->addReply($this->createTestUser(), 'Hello');

    Notification::assertSentTo($follower, TicketReplyNotification::class);
});

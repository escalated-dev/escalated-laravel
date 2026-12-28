<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Notifications\TicketStatusChangedNotification;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();
});

function mailedTo(string $email): Closure
{
    return fn ($notification, array $channels, AnonymousNotifiable $notifiable) => ($notifiable->routes['mail'] ?? null) === $email
        && $channels === ['mail'];
}

function guestTicket(array $attributes = []): Ticket
{
    return Ticket::factory()->create($attributes + [
        'guest_name' => 'Gina', 'guest_email' => 'gina@example.com', 'guest_token' => str_repeat('g', 64),
    ]);
}

function guestReply(Ticket $ticket, array $attributes = []): Reply
{
    return Reply::create($attributes + [
        'ticket_id' => $ticket->id, 'body' => 'Still broken.', 'is_internal_note' => false,
        'type' => 'reply', 'author_type' => null, 'author_id' => null,
    ]);
}

it('mails a guest the new-ticket confirmation', function () {
    guestTicket();

    Notification::assertSentOnDemand(NewTicketNotification::class, mailedTo('gina@example.com'));
});

it('mails a guest an agent reply, but not their own reply', function () {
    $ticket = guestTicket();
    $agent = $this->createAgent();

    guestReply($ticket);
    Notification::assertSentOnDemandTimes(TicketReplyNotification::class, 0);

    $ticket->addReply($agent, 'We are on it.');
    Notification::assertSentOnDemand(TicketReplyNotification::class, mailedTo('gina@example.com'));
});

it('mails a guest an automatic workflow reply', function () {
    $ticket = guestTicket();

    guestReply($ticket, ['body' => 'Thanks, we got it.', 'metadata' => ['workflow_id' => 1]]);

    Notification::assertSentOnDemand(TicketReplyNotification::class, mailedTo('gina@example.com'));
});

it('does not mail a guest an internal note', function () {
    $ticket = guestTicket();

    $ticket->addReply($this->createAgent(), 'Customer seems upset.', isNote: true);

    Notification::assertSentOnDemandTimes(TicketReplyNotification::class, 0);
});

it('does not mail a guest each agent line of a live chat', function () {
    $ticket = guestTicket(['status' => TicketStatus::Live, 'channel' => 'chat']);

    $ticket->addReply($this->createAgent(), 'Hi, how can I help?');

    Notification::assertSentOnDemandTimes(TicketReplyNotification::class, 0);
});

it('mails a guest when their ticket is resolved', function () {
    $ticket = guestTicket();

    $ticket->markResolved($this->createAgent());

    Notification::assertSentOnDemand(TicketStatusChangedNotification::class, mailedTo('gina@example.com'));
});

it('mails the guest, never the shared guest account, in guest_user mode', function () {
    $shared = $this->createTestUser(['name' => 'Guest Submissions', 'email' => 'guests@example.com']);
    EscalatedSettings::set('guest_policy_mode', 'guest_user');
    EscalatedSettings::set('guest_policy_user_id', (string) $shared->id);
    $ticket = guestTicket(['requester_type' => $shared->getMorphClass(), 'requester_id' => $shared->id]);
    $agent = $this->createAgent();

    guestReply($ticket);
    $ticket->addReply($agent, 'We are on it.');
    $ticket->markResolved($agent);

    Notification::assertNothingSentTo($shared);
    Notification::assertSentOnDemand(NewTicketNotification::class, mailedTo('gina@example.com'));
    Notification::assertSentOnDemandTimes(TicketReplyNotification::class, 1);
    Notification::assertSentOnDemand(TicketReplyNotification::class, mailedTo('gina@example.com'));
    Notification::assertSentOnDemand(TicketStatusChangedNotification::class, mailedTo('gina@example.com'));
});

it('never notifies the shared guest account about mail from an unidentified sender', function () {
    $shared = $this->createTestUser(['name' => 'Guest Submissions', 'email' => 'guests@example.com']);
    EscalatedSettings::set('guest_policy_mode', 'guest_user');
    EscalatedSettings::set('guest_policy_user_id', (string) $shared->id);
    $agent = $this->createAgent();

    $ticket = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: '', fromName: 'jane@example.org, bob@example.com', toEmail: 'support@example.com',
        subject: 'Hi', bodyText: 'Hello', bodyHtml: null,
    ))->ticket;
    guestReply($ticket);
    $ticket->addReply($agent, 'We are on it.');
    $ticket->markResolved($agent);

    Notification::assertNothingSentTo($shared);
    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
    expect($ticket->requester_id)->toBeNull()
        ->and($ticket->isGuest())->toBeTrue()
        ->and($ticket->requester_name)->toBe('jane@example.org, bob@example.com');
});

it('notifies a signed-in requester once, not again at their guest address', function () {
    $customer = $this->createTestUser(['email' => 'gina@example.com']);
    guestTicket(['requester_type' => $customer->getMorphClass(), 'requester_id' => $customer->id]);

    Notification::assertSentTo($customer, NewTicketNotification::class);
    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
});

it('sends guests nothing while mail is not a notification channel', function () {
    config(['escalated.notifications.channels' => ['database']]);
    $ticket = guestTicket();
    $ticket->addReply($this->createAgent(), 'We are on it.');

    Notification::assertSentOnDemandTimes(NewTicketNotification::class, 0);
    Notification::assertSentOnDemandTimes(TicketReplyNotification::class, 0);
});

it('links guest mail to the guest ticket lookup, not the signed-in customer page', function () {
    $ticket = guestTicket();
    $reply = $ticket->addReply($this->createAgent(), 'We are on it.');
    $guest = (new AnonymousNotifiable)->route('mail', 'gina@example.com');

    $mails = [
        (new NewTicketNotification($ticket))->toMail($guest),
        (new TicketReplyNotification($reply))->toMail($guest),
        (new TicketStatusChangedNotification($ticket, TicketStatus::Open, TicketStatus::Resolved))->toMail($guest),
    ];

    foreach ($mails as $mail) {
        expect($mail->viewData['url'])->toBe(route('escalated.guest.tickets.create'))
            ->and((string) $mail->render())->toContain(route('escalated.guest.tickets.create'))
            ->not->toContain('/support/'.$ticket->reference);
    }
});

it('leaves the link out of guest mail while guest tickets are off', function () {
    EscalatedSettings::set('guest_tickets_enabled', '0');
    $ticket = guestTicket();
    $mail = (new NewTicketNotification($ticket))->toMail((new AnonymousNotifiable)->route('mail', 'gina@example.com'));

    expect($mail->viewData['url'])->toBeNull()
        ->and((string) $mail->render())->toContain($ticket->reference)->not->toContain('/support/');
});

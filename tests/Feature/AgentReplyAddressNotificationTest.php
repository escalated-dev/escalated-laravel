<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\SlaBreachNotification;
use Escalated\Laravel\Notifications\TicketAssignedNotification;
use Escalated\Laravel\Notifications\TicketEscalatedNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Notifications\TicketResolvedNotification;
use Escalated\Laravel\Notifications\TicketStatusChangedNotification;
use Escalated\Laravel\Notifications\WorkflowNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\Mime\Email;

/*
 * Which Reply-To each recipient's copy of a notification carries, and
 * what the agent reply option adds to the body.
 */

beforeEach(function () {
    config(['escalated.email.inbound_secret' => 'test-secret', 'escalated.email.domain' => 'support.example.com']);
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent || (bool) $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);

    $this->customer = $this->createTestUser(['email' => 'sam@customer.test']);
    $this->agent = $this->createAgent(['email' => 'dana@example.com']);
    $this->ticket = Ticket::factory()->create([
        'requester_type' => $this->customer->getMorphClass(),
        'requester_id' => $this->customer->id,
        'description' => 'The printer is on fire.',
    ]);
    $this->reply = Reply::factory()->create([
        'ticket_id' => $this->ticket->id,
        'author_type' => $this->customer->getMorphClass(),
        'author_id' => $this->customer->id,
        'body' => 'It is still smoking.',
    ]);
});

/** @return array<string, Closure(Ticket, Reply): object> */
function everyThreadedNotification(): array
{
    return [
        'new ticket' => fn ($ticket) => new NewTicketNotification($ticket),
        'reply' => fn ($ticket, $reply) => new TicketReplyNotification($reply),
        'assigned' => fn ($ticket) => new TicketAssignedNotification($ticket),
        'escalated' => fn ($ticket) => new TicketEscalatedNotification($ticket, 'too slow'),
        'resolved' => fn ($ticket) => new TicketResolvedNotification($ticket),
        'status changed' => fn ($ticket) => new TicketStatusChangedNotification($ticket, TicketStatus::Open, TicketStatus::InProgress),
        'sla breach' => fn ($ticket) => new SlaBreachNotification($ticket, 'first_response'),
        'workflow' => fn ($ticket) => new WorkflowNotification($ticket, 'Escalate VIP', 'Look at this'),
    ];
}

function replyToOf(MailMessage $mail): string
{
    $email = new Email;
    foreach ($mail->callbacks as $callback) {
        $callback($email);
    }

    return $email->getReplyTo()[0]->toString();
}

it('gives every recipient today\'s Reply-To while agent replies are off', function () {
    $expected = MessageIdUtil::buildReplyTo($this->ticket->id, 'test-secret', 'support.example.com');

    foreach (everyThreadedNotification() as $name => $make) {
        $notification = $make($this->ticket, $this->reply);
        foreach ([$this->agent, $this->customer] as $recipient) {
            expect(replyToOf($notification->toMail($recipient)))->toBe($expected, $name);
        }
    }
});

it('gives a staff recipient their own Reply-To while agent replies are on', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => true]);
    $agentAddress = MessageIdUtil::buildAgentReplyTo($this->ticket->id, $this->agent->id, 'test-secret', 'support.example.com');
    $requesterAddress = MessageIdUtil::buildReplyTo($this->ticket->id, 'test-secret', 'support.example.com');

    foreach (everyThreadedNotification() as $name => $make) {
        $notification = $make($this->ticket, $this->reply);
        expect(replyToOf($notification->toMail($this->agent)))->toBe($agentAddress, $name)
            ->and(replyToOf($notification->toMail($this->customer)))->toBe($requesterAddress, $name);
    }
});

it('keeps the requester Reply-To for a staff member who is the requester', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => true]);
    $ticket = Ticket::factory()->create(['requester_type' => $this->agent->getMorphClass(), 'requester_id' => $this->agent->id]);

    expect(replyToOf((new NewTicketNotification($ticket))->toMail($this->agent)))
        ->toBe(MessageIdUtil::buildReplyTo($ticket->id, 'test-secret', 'support.example.com'));
});

it('keeps the requester Reply-To for a recipient who is not staff', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => true]);
    $follower = $this->createTestUser(['email' => 'follower@customer.test']);

    expect(replyToOf((new TicketReplyNotification($this->reply))->toMail($follower)))
        ->toBe(MessageIdUtil::buildReplyTo($this->ticket->id, 'test-secret', 'support.example.com'));
});

it('sets no Reply-To without an inbound secret, even with agent replies on', function () {
    config(['escalated.email.inbound_secret' => '', 'escalated.inbound_email.agent_replies.enabled' => true]);
    $email = new Email;
    foreach ((new NewTicketNotification($this->ticket))->toMail($this->agent)->callbacks as $callback) {
        $callback($email);
    }

    expect($email->getReplyTo())->toBe([]);
});

it('adds no marker or hint to the mail while the options are off', function () {
    $html = (string) (new TicketReplyNotification($this->reply))->toMail($this->agent)->render();

    expect($html)->not->toContain('##-')->not->toContain('#note');
});

it('shows the customer\'s words, the marker and the agent hint in agent notifications', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => true]);

    $reply = (string) (new TicketReplyNotification($this->reply))->toMail($this->agent)->render();
    $new = (string) (new NewTicketNotification($this->ticket))->toMail($this->agent)->render();
    $customerCopy = (string) (new TicketReplyNotification($this->reply))->toMail($this->customer)->render();

    expect($reply)->toContain('##- Reply above this line -##')
        ->toContain('Reply to this email to answer the customer, or start with #note for an internal note.')
        ->toContain('It is still smoking.')
        ->and($new)->toContain('Reply to this email to answer the customer')->toContain('The printer is on fire.')
        ->and($customerCopy)->toContain('##- Reply above this line -##')->not->toContain('#note');
});

it('adds the marker for requesters when only requester stripping is on', function () {
    EscalatedSettings::set('strip_quoted_requester_replies', '1');

    $html = (string) (new TicketReplyNotification($this->reply))->toMail($this->customer)->render();

    expect($html)->toContain('##- Reply above this line -##');
});

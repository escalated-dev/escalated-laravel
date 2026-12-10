<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/*
 * inbound_email.reopen_on_reply: what an emailed reply does to a resolved
 * or closed ticket, set separately for requester and agent replies.
 */

beforeEach(function () {
    config([
        'escalated.email.inbound_secret' => 'test-secret',
        'escalated.email.domain' => 'support.example.com',
        'escalated.inbound_email.agent_replies.enabled' => true,
        'escalated.inbound_email.agent_replies.trusted_authserv_ids' => ['mx.test'],
    ]);
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent || (bool) $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();

    $this->customer = $this->createTestUser(['email' => 'sam@customer.test']);
    $this->agent = $this->createAgent(['email' => 'dana@example.com']);
});

function ticketIn(TicketStatus $status, $customer): Ticket
{
    $ticket = Ticket::factory()->create([
        'requester_type' => $customer->getMorphClass(),
        'requester_id' => $customer->id,
    ]);
    $ticket->forceFill(['status' => $status->value])->saveQuietly();

    return $ticket->fresh();
}

function emailedReply(string $kind, Ticket $ticket, $agent): void
{
    $to = $kind === 'agent'
        ? MessageIdUtil::buildAgentReplyTo($ticket->id, $agent->id, 'test-secret', 'support.example.com')
        : MessageIdUtil::buildReplyTo($ticket->id, 'test-secret', 'support.example.com');

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: $kind === 'agent' ? 'dana@example.com' : 'sam@customer.test',
        fromName: null,
        toEmail: $to,
        subject: 'RE: hello',
        bodyText: 'One more thing.',
        bodyHtml: null,
        messageId: '<'.uniqid('', true).'@mail.test>',
        authentication: SenderAuthentication::fromAuthenticationResults('mx.test; dmarc=pass header.from='.($kind === 'agent' ? 'example.com' : 'customer.test')),
    ), 'mailgun');

    expect($inbound->status)->toBe('processed')
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(1);
}

it('follows reopen_on_reply for each kind of reply and each value', function (string $kind, string $mode, TicketStatus $from, TicketStatus $expected) {
    config(["escalated.inbound_email.reopen_on_reply.{$kind}" => $mode]);
    $ticket = ticketIn($from, $this->customer);

    emailedReply($kind, $ticket, $this->agent);

    expect($ticket->fresh()->status)->toBe($expected);
})->with([
    'requester, always, resolved' => ['requester', 'always', TicketStatus::Resolved, TicketStatus::Reopened],
    'requester, always, closed' => ['requester', 'always', TicketStatus::Closed, TicketStatus::Reopened],
    'requester, resolved_only, resolved' => ['requester', 'resolved_only', TicketStatus::Resolved, TicketStatus::Reopened],
    'requester, resolved_only, closed' => ['requester', 'resolved_only', TicketStatus::Closed, TicketStatus::Closed],
    'requester, never, resolved' => ['requester', 'never', TicketStatus::Resolved, TicketStatus::Resolved],
    'requester, never, closed' => ['requester', 'never', TicketStatus::Closed, TicketStatus::Closed],
    'agent, always, resolved' => ['agent', 'always', TicketStatus::Resolved, TicketStatus::Reopened],
    'agent, always, closed' => ['agent', 'always', TicketStatus::Closed, TicketStatus::Reopened],
    'agent, resolved_only, resolved' => ['agent', 'resolved_only', TicketStatus::Resolved, TicketStatus::Reopened],
    'agent, resolved_only, closed' => ['agent', 'resolved_only', TicketStatus::Closed, TicketStatus::Closed],
    'agent, never, resolved' => ['agent', 'never', TicketStatus::Resolved, TicketStatus::Resolved],
    'agent, never, closed' => ['agent', 'never', TicketStatus::Closed, TicketStatus::Closed],
]);

it('reopens on requester replies and leaves agent replies alone by default', function () {
    $requesterTicket = ticketIn(TicketStatus::Closed, $this->customer);
    $agentTicket = ticketIn(TicketStatus::Resolved, $this->customer);

    emailedReply('requester', $requesterTicket, $this->agent);
    emailedReply('agent', $agentTicket, $this->agent);

    expect($requesterTicket->fresh()->status)->toBe(TicketStatus::Reopened)
        ->and($agentTicket->fresh()->status)->toBe(TicketStatus::Resolved);
});

it('falls back to the defaults when config holds an unknown value or no key at all', function () {
    config(['escalated.inbound_email.reopen_on_reply' => ['requester' => 'sometimes']]);
    $requesterTicket = ticketIn(TicketStatus::Resolved, $this->customer);
    $agentTicket = ticketIn(TicketStatus::Resolved, $this->customer);

    emailedReply('requester', $requesterTicket, $this->agent);
    emailedReply('agent', $agentTicket, $this->agent);

    expect($requesterTicket->fresh()->status)->toBe(TicketStatus::Reopened)
        ->and($agentTicket->fresh()->status)->toBe(TicketStatus::Resolved);
});

it('lets the admin setting override config', function (string $kind, string $configured, string $saved, TicketStatus $expected) {
    config(["escalated.inbound_email.reopen_on_reply.{$kind}" => $configured]);
    EscalatedSettings::set("reopen_on_{$kind}_reply", $saved);
    $ticket = ticketIn(TicketStatus::Resolved, $this->customer);

    emailedReply($kind, $ticket, $this->agent);

    expect($ticket->fresh()->status)->toBe($expected);
})->with([
    'requester: config always, setting never' => ['requester', 'always', 'never', TicketStatus::Resolved],
    'agent: config never, setting always' => ['agent', 'never', 'always', TicketStatus::Reopened],
]);

it('does not reopen for an internal note sent by email', function () {
    config(['escalated.inbound_email.reopen_on_reply.agent' => 'always']);
    $ticket = ticketIn(TicketStatus::Resolved, $this->customer);

    app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'dana@example.com', fromName: null,
        toEmail: MessageIdUtil::buildAgentReplyTo($ticket->id, $this->agent->id, 'test-secret', 'support.example.com'),
        subject: 'RE: hello', bodyText: "#note\nChecked the logs.", bodyHtml: null,
        authentication: SenderAuthentication::fromAuthenticationResults('mx.test; dmarc=pass header.from=example.com'),
    ), 'mailgun');

    expect($ticket->fresh()->status)->toBe(TicketStatus::Resolved)
        ->and(Reply::sole()->is_internal_note)->toBeTrue();
});

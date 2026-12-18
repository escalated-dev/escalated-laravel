<?php

use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Support\Facades\Notification;

/*
 * Quoted history on a requester's emailed reply: kept as before by
 * default, cut when strip_quoted_requester_replies is on.
 */

beforeEach(function () {
    config(['escalated.email.inbound_secret' => 'test-secret', 'escalated.email.domain' => 'support.example.com']);
    Notification::fake();
    $this->customer = $this->createTestUser(['email' => 'sam@customer.test']);
    $this->ticket = Ticket::factory()->create([
        'requester_type' => $this->customer->getMorphClass(),
        'requester_id' => $this->customer->id,
    ]);
    $this->body = file_get_contents(dirname(__DIR__).'/Fixtures/email-replies/apple-ios.txt');
});

function requesterReply(Ticket $ticket, string $body): Reply
{
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'sam@customer.test', fromName: null,
        toEmail: MessageIdUtil::buildReplyTo($ticket->id, 'test-secret', 'support.example.com'),
        subject: 'RE: hello', bodyText: $body, bodyHtml: null,
    ), 'mailgun');

    return Reply::findOrFail($inbound->reply_id);
}

it('keeps a requester reply whole by default, as before', function () {
    expect(requesterReply($this->ticket, $this->body)->body)->toBe($this->body);
});

it('cuts quoted history from a requester reply when turned on in config', function () {
    config(['escalated.inbound_email.strip_quoted_requester_replies' => true]);

    expect(requesterReply($this->ticket, $this->body)->body)->toBe("Thanks, that fixed it.\n\nSent from my iPhone");
});

it('cuts quoted history from a requester reply when turned on in Settings', function () {
    EscalatedSettings::set('strip_quoted_requester_replies', '1');

    expect(requesterReply($this->ticket, $this->body)->body)->toBe("Thanks, that fixed it.\n\nSent from my iPhone");
});

it('opens a new ticket from a forwarded message with its quoted history intact', function () {
    config(['escalated.inbound_email.strip_quoted_requester_replies' => true]);
    $body = "Please look at this.\n\n-----Original Message-----\nFrom: Vendor\nSent: Monday\n\nThe order is late.";

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'sam@customer.test', fromName: null, toEmail: 'support@support.example.com',
        subject: 'FW: late order', bodyText: $body, bodyHtml: null,
    ), 'mailgun');

    expect(Ticket::find($inbound->ticket_id)->description)->toBe($body);
});

<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\AgentEmailReplyRejectedNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Services\InboundEmailService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/*
 * Agent reply by email: a staff member answers a notification from their
 * own mailbox and the reply posts on the ticket as them.
 */

beforeEach(function () {
    config([
        'escalated.email.inbound_secret' => 'test-secret',
        'escalated.email.domain' => 'support.example.com',
        'escalated.inbound_email.agent_replies.enabled' => true,
        // The authserv-id dmarcPass() writes: our own receiving server.
        'escalated.inbound_email.agent_replies.trusted_authserv_ids' => ['mx.support.example.com'],
    ]);
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent || (bool) $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();

    $this->customer = $this->createTestUser(['name' => 'Sam Customer', 'email' => 'sam@customer.test']);
    $this->agent = $this->createAgent(['name' => 'Dana Agent', 'email' => 'dana@example.com']);
    $this->ticket = Ticket::factory()->create([
        'reference' => 'ESC-00042',
        'subject' => 'Printer on fire',
        'requester_type' => $this->customer->getMorphClass(),
        'requester_id' => $this->customer->id,
    ]);
});

function dmarcPass(string $domain = 'example.com'): array
{
    return SenderAuthentication::fromAuthenticationResults("mx.support.example.com; dmarc=pass header.from={$domain}");
}

function agentAddress(Ticket $ticket, $user): string
{
    return MessageIdUtil::buildAgentReplyTo($ticket->id, $user->getKey(), 'test-secret', 'support.example.com');
}

function agentEmail(string $to, array $overrides = []): InboundMessage
{
    return new InboundMessage(...array_merge([
        'fromEmail' => 'dana@example.com',
        'fromName' => 'Dana Agent',
        'toEmail' => $to,
        'subject' => 'RE: [ESC-00042] Printer on fire',
        'bodyText' => 'The replacement ships Monday.',
        'bodyHtml' => null,
        'messageId' => '<'.uniqid('agent-', true).'@example.com>',
        'authentication' => dmarcPass(),
    ], $overrides));
}

function processInbound(InboundMessage $message): InboundEmail
{
    return app(InboundEmailService::class)->process($message, 'postmark');
}

function rejectionNoticesTo(string $email): int
{
    return Notification::sent(
        new AnonymousNotifiable,
        AgentEmailReplyRejectedNotification::class,
        fn ($notification, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === $email,
    )->count();
}

it('posts an agent reply on the ticket and mails the customer once', function () {
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    $reply = Reply::sole();
    expect($inbound->status)->toBe('processed')
        ->and($inbound->ticket_id)->toBe($this->ticket->id)
        ->and($inbound->reply_id)->toBe($reply->id)
        ->and($reply->ticket_id)->toBe($this->ticket->id)
        ->and((string) $reply->author_id)->toBe((string) $this->agent->id)
        ->and($reply->author_type)->toBe($this->agent->getMorphClass())
        ->and($reply->is_internal_note)->toBeFalse()
        ->and($reply->body)->toBe('The replacement ships Monday.')
        ->and(Ticket::count())->toBe(1);

    Notification::assertSentToTimes($this->customer, TicketReplyNotification::class, 1);
    expect(rejectionNoticesTo('dana@example.com'))->toBe(0);
});

it('finds the agent address in Delivered-To when the adapter reports another recipient', function () {
    $inbound = processInbound(agentEmail('support@support.example.com', [
        'headers' => ['Delivered-To' => agentAddress($this->ticket, $this->agent)],
    ]));

    expect($inbound->status)->toBe('processed')->and(Reply::count())->toBe(1);
});

it('keeps today\'s behaviour for an agent writing to the requester address', function () {
    $requesterAddress = MessageIdUtil::buildReplyTo($this->ticket->id, 'test-secret', 'support.example.com');

    $inbound = processInbound(agentEmail($requesterAddress));

    expect($inbound->status)->toBe('processed')
        ->and($inbound->ticket_id)->not->toBe($this->ticket->id)
        ->and(Ticket::count())->toBe(2)
        ->and(Reply::where('ticket_id', $this->ticket->id)->count())->toBe(0);
});

it('rejects a reply from another From address and tells the agent at their stored address', function () {
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['fromEmail' => 'attacker@evil.test']));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_SENDER_MISMATCH)
        ->and(Ticket::count())->toBe(1)
        ->and(Reply::count())->toBe(0)
        ->and(rejectionNoticesTo('dana@example.com'))->toBe(1)
        ->and(rejectionNoticesTo('attacker@evil.test'))->toBe(0);
    Notification::assertNotSentTo($this->customer, TicketReplyNotification::class);
});

it('rejects a reply that fails DMARC while authentication is required', function () {
    $failed = SenderAuthentication::fromAuthenticationResults('mx.support.example.com; spf=fail smtp.mailfrom=example.com; dkim=none; dmarc=fail header.from=example.com');

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['authentication' => $failed]));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_NOT_AUTHENTICATED)
        ->and(Reply::count())->toBe(0)
        ->and(Ticket::count())->toBe(1)
        ->and(rejectionNoticesTo('dana@example.com'))->toBe(1);
});

it('rejects a reply with no authentication results while authentication is required', function () {
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['authentication' => null]));

    expect($inbound->status)->toBe('rejected')->and($inbound->error_message)->toBe('not_authenticated');
});

it('rejects header results while no trusted authserv-id is configured, and says setup is unfinished', function () {
    config(['escalated.inbound_email.agent_replies.trusted_authserv_ids' => []]);

    // A passing header, as the sender could have written it themselves.
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_AUTHENTICATION_NOT_CONFIGURED)
        ->and(Reply::count())->toBe(0)
        ->and(Ticket::count())->toBe(1);

    $notice = Notification::sent(new AnonymousNotifiable, AgentEmailReplyRejectedNotification::class)->first();
    expect($notice->toMail(new AnonymousNotifiable)->introLines[0])
        ->toContain('An administrator needs to finish the setup');
});

it('accepts header results from a trusted authserv-id set on the admin settings page', function () {
    config(['escalated.inbound_email.agent_replies.trusted_authserv_ids' => []]);
    EscalatedSettings::set('agent_replies_trusted_authserv_ids', 'mx.other.test, MX.Support.Example.com');

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($inbound->status)->toBe('processed')->and(Reply::count())->toBe(1);
});

it('rejects header results from an authserv-id that is not trusted', function () {
    $forged = SenderAuthentication::fromAuthenticationResults('mx.attacker.test; dmarc=pass header.from=example.com');

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['authentication' => $forged]));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_NOT_AUTHENTICATED)
        ->and(Reply::count())->toBe(0);
});

it('accepts SES verdicts with no trusted authserv-id configured', function () {
    config(['escalated.inbound_email.agent_replies.trusted_authserv_ids' => []]);
    $ses = SenderAuthentication::fromSesReceipt(['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'PASS']], 'dana@example.com');

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['authentication' => $ses]));

    expect($inbound->status)->toBe('processed')->and(Reply::count())->toBe(1);
});

it('accepts an unauthenticated reply when authentication is not required', function () {
    config(['escalated.inbound_email.agent_replies.require_authentication' => false]);

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['authentication' => null]));

    expect($inbound->status)->toBe('processed')->and(Reply::count())->toBe(1);
});

it('rejects a tampered or re-pointed address without a notice', function (Closure $address) {
    $other = $this->createAgent(['name' => 'Other', 'email' => 'other@example.com']);

    $inbound = processInbound(agentEmail($address($this->ticket, $this->agent, $other)));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_INVALID_ADDRESS)
        ->and(Ticket::count())->toBe(1)
        ->and(Reply::count())->toBe(0);
    Notification::assertSentOnDemandTimes(AgentEmailReplyRejectedNotification::class, 0);
})->with([
    'tampered MAC' => [fn ($ticket, $agent) => preg_replace('/\.[a-f0-9]{16}@/', '.0123456789abcdef@', agentAddress($ticket, $agent))],
    'another user id' => [fn ($ticket, $agent, $other) => str_replace(".a{$agent->id}.", ".a{$other->id}.", agentAddress($ticket, $agent))],
    'another ticket id' => [fn ($ticket, $agent) => str_replace("reply+{$ticket->id}.", 'reply+'.($ticket->id + 1).'.', agentAddress($ticket, $agent))],
]);

it('rejects a reply from an agent who lost access to the ticket\'s department', function () {
    config(['escalated.visibility' => 'department']);
    $department = Department::factory()->create();
    $this->ticket->update(['department_id' => $department->id]);

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_NO_ACCESS)
        ->and(Reply::count())->toBe(0)
        ->and(rejectionNoticesTo('dana@example.com'))->toBe(1);

    // Back in the department, the same kind of reply posts.
    $department->agents()->attach($this->agent);
    expect(processInbound(agentEmail(agentAddress($this->ticket, $this->agent)))->status)->toBe('processed');
});

it('rejects a reply from someone who is no longer staff', function () {
    $this->agent->update(['is_agent' => false]);

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($inbound->status)->toBe('rejected')->and($inbound->error_message)->toBe('no_access');
});

it('rejects a reply from a domain that is not allowed', function () {
    config(['escalated.inbound_email.agent_replies.allowed_domains' => ['corp.example.net']]);

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($inbound->status)->toBe('rejected')->and($inbound->error_message)->toBe('domain_not_allowed');

    EscalatedSettings::set('agent_replies_allowed_domains', 'example.com, corp.example.net');
    expect(processInbound(agentEmail(agentAddress($this->ticket, $this->agent)))->status)->toBe('processed');
});

it('saves only the new text of an agent reply with quoted history', function (string $fixture, string $expected) {
    $body = file_get_contents(dirname(__DIR__).'/Fixtures/email-replies/'.$fixture);

    processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['bodyText' => $body]));

    expect(Reply::sole()->body)->toBe($expected);
})->with([
    'Gmail' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"],
    'Outlook' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"],
    'Apple Mail' => ['apple-macos.txt', "Will do, I'll send the label today."],
]);

it('saves only the new markup of an HTML-only agent reply', function () {
    $html = file_get_contents(dirname(__DIR__).'/Fixtures/email-replies/outlook.html');

    processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['bodyText' => null, 'bodyHtml' => $html]));

    expect(Reply::sole()->body)->toContain('<i>Monday</i>')->not->toContain('From:')->not->toContain('Reply above this line');
});

it('rejects an agent reply with nothing above the quote', function () {
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), [
        'bodyText' => "On Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> ##- Reply above this line -##\n> old",
    ]));

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe('empty_body')
        ->and(Reply::count())->toBe(0);
});

it('saves a #note reply as an internal note and does not mail the customer', function () {
    processInbound(agentEmail(agentAddress($this->ticket, $this->agent), [
        'bodyText' => "\n#note\nCustomer is on the legacy plan, check billing first.\n\nOn Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> old",
    ]));

    $reply = Reply::sole();
    expect($reply->is_internal_note)->toBeTrue()
        ->and($reply->body)->toBe('Customer is on the legacy plan, check billing first.')
        ->and((string) $reply->author_id)->toBe((string) $this->agent->id);
    Notification::assertNotSentTo($this->customer, TicketReplyNotification::class);
});

it('treats #note only as an exact first line', function () {
    processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['bodyText' => "See #note below\n#note"]));

    expect(Reply::sole()->is_internal_note)->toBeFalse();
});

it('stores attachments on the agent reply', function () {
    Storage::fake('local');

    processInbound(agentEmail(agentAddress($this->ticket, $this->agent), [
        'attachments' => [['filename' => 'label.pdf', 'content' => 'pdf bytes', 'contentType' => 'application/pdf', 'size' => 9]],
    ]));

    expect(Reply::sole()->attachments()->count())->toBe(1);
});

it('ignores an out-of-office reply from an agent without a notice', function () {
    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), [
        'fromEmail' => 'dana@example.com',
        'headers' => ['Auto-Submitted' => 'auto-replied'],
        'bodyText' => 'I am out of the office until Monday.',
        'authentication' => null,
    ]));

    expect($inbound->status)->toBe('ignored')
        ->and(Reply::count())->toBe(0)
        ->and(Ticket::count())->toBe(1);
    Notification::assertSentOnDemandTimes(AgentEmailReplyRejectedNotification::class, 0);
});

it('rate-limits rejection notices per person', function () {
    RateLimiter::clear('escalated:agent-reply-rejected:'.$this->agent->getMorphClass().':'.$this->agent->id);

    foreach (range(1, 5) as $i) {
        processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['fromEmail' => "spoof{$i}@evil.test"]));
    }

    expect(InboundEmail::rejected()->count())->toBe(5)
        ->and(rejectionNoticesTo('dana@example.com'))->toBe(3);
});

it('sends no rejection notice when notices are turned off', function () {
    EscalatedSettings::set('agent_replies_notify_on_rejection', '0');

    $inbound = processInbound(agentEmail(agentAddress($this->ticket, $this->agent), ['fromEmail' => 'x@evil.test']));

    expect($inbound->status)->toBe('rejected');
    Notification::assertSentOnDemandTimes(AgentEmailReplyRejectedNotification::class, 0);
});

it('reserves agent addresses even when staff replies are unavailable', function (bool $enabled, string $secret) {
    Notification::fake();
    config([
        'escalated.inbound_email.agent_replies.enabled' => $enabled,
        'escalated.email.inbound_secret' => $secret,
    ]);

    $message = agentEmail(agentAddress($this->ticket, $this->agent));
    $inbound = processInbound($message);

    expect($inbound->status)->toBe('rejected')
        ->and($inbound->error_message)->toBe(InboundEmailService::REJECT_INVALID_ADDRESS)
        ->and(processInbound($message)->id)->toBe($inbound->id)
        ->and(Ticket::count())->toBe(1)
        ->and(Reply::count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'feature off' => [false, 'test-secret'],
    'secret removed' => [true, ''],
]);

it('lets the admin setting switch agent replies on over config', function () {
    config(['escalated.inbound_email.agent_replies.enabled' => false]);
    EscalatedSettings::set('agent_replies_enabled', '1');

    expect(processInbound(agentEmail(agentAddress($this->ticket, $this->agent)))->status)->toBe('processed')
        ->and(Reply::count())->toBe(1);
});

it('leaves a resolved ticket resolved after an agent reply by default', function () {
    $this->ticket->update(['status' => TicketStatus::Resolved, 'resolved_at' => now()]);

    processInbound(agentEmail(agentAddress($this->ticket, $this->agent)));

    expect($this->ticket->fresh()->status)->toBe(TicketStatus::Resolved);
});

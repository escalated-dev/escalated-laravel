<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Models\Attachment;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\InboundEmailService;
use Escalated\Laravel\Tests\Fixtures\VerifiableTestUser;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['escalated.inbound_email.enabled' => true]);
    Notification::fake();
});

it('writes inbound email attachment bytes privately through the shared storage service', function () {
    $disk = Storage::fake('local');
    $verified = Mockery::mock($disk);
    $verified->shouldReceive('put')->once()->withArgs(fn ($path, $content, $options) => $content === 'parcel bytes' && $options === ['visibility' => 'private'])
        ->andReturnUsing(fn ($path, $content, $options) => $disk->put($path, $content, $options));
    Storage::set('local', $verified);
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.test', fromName: 'Customer', toEmail: 'support@example.test',
        subject: 'Parcel damage', bodyText: 'Photo attached', bodyHtml: null,
        attachments: [['filename' => 'parcel.jpg', 'content' => 'parcel bytes', 'contentType' => 'image/jpeg', 'size' => 1]],
    ));
    expect($inbound->status)->toBe('processed')
        ->and(Attachment::sole()->disk)->toBe('local')
        ->and(Attachment::sole()->size)->toBe(12);
});

it('does not create an attachment record when inbound byte storage fails', function () {
    $disk = Mockery::mock(Storage::fake('local'));
    $disk->shouldReceive('put')->andReturn(false);
    Storage::set('local', $disk);
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.test', fromName: 'Customer', toEmail: 'support@example.test',
        subject: 'Parcel damage', bodyText: 'Photo attached', bodyHtml: null,
        attachments: [['filename' => 'parcel.jpg', 'content' => 'parcel bytes', 'contentType' => 'image/jpeg']],
    ));
    expect($inbound->status)->toBe('failed')->and(Attachment::count())->toBe(0);
});

it('creates a new ticket from inbound email for a registered user', function () {
    $user = $this->createTestUser(['email' => 'customer@example.com']);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'I need help with login',
        bodyText: 'I cannot log in to my account.',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->status)->toBe('processed');
    expect($inbound->ticket_id)->not->toBeNull();

    $ticket = Ticket::find($inbound->ticket_id);
    expect($ticket->subject)->toBe('I need help with login');
    expect($ticket->description)->toBe('I cannot log in to my account.');
    expect($ticket->channel->value)->toBe('email');
    expect($ticket->requester_id)->toBe($user->id);
});

it('creates a guest ticket when sender email is not a registered user', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'stranger@unknown.com',
        fromName: 'Some Stranger',
        toEmail: 'support@example.com',
        subject: 'Product question',
        bodyText: 'What is your return policy?',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'postmark');

    expect($inbound->status)->toBe('processed');

    $ticket = Ticket::find($inbound->ticket_id);
    expect($ticket->requester_type)->toBeNull();
    expect($ticket->guest_name)->toBe('Some Stranger');
    expect($ticket->guest_email)->toBe('stranger@unknown.com');
    expect($ticket->guest_token)->not->toBeNull();
    expect($ticket->channel->value)->toBe('email');
});

it('adds a reply to existing ticket when subject contains reference', function () {
    $user = $this->createTestUser(['email' => 'customer@example.com']);
    $ticket = Ticket::factory()->create([
        'reference' => 'ESC-00001',
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'RE: [ESC-00001] I need help with login',
        bodyText: 'Thanks, that fixed it!',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->status)->toBe('processed');
    expect($inbound->ticket_id)->toBe($ticket->id);
    expect($inbound->reply_id)->not->toBeNull();

    $this->assertDatabaseHas(Reply::class, [
        'ticket_id' => $ticket->id,
        'body' => 'Thanks, that fixed it!',
    ]);
});

it('adds a guest reply to existing ticket when sender is not registered', function () {
    $ticket = Ticket::factory()->create([
        'reference' => 'ESC-00002',
        'requester_type' => null,
        'guest_email' => 'guest@example.com',
    ]);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'guest@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'RE: [ESC-00002] My issue',
        bodyText: 'Still having problems.',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'ses');

    expect($inbound->status)->toBe('processed');
    expect($inbound->ticket_id)->toBe($ticket->id);
    expect($inbound->reply_id)->not->toBeNull();
});

it('reopens a resolved ticket when a reply comes in', function () {
    $user = $this->createTestUser(['email' => 'customer@example.com']);
    $ticket = Ticket::factory()->create([
        'reference' => 'ESC-00003',
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
        'status' => TicketStatus::Resolved,
        'resolved_at' => now(),
    ]);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'RE: [ESC-00003] Still broken',
        bodyText: 'The issue is back.',
        bodyHtml: null,
    );

    $service->process($message, 'mailgun');

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Reopened);
});

it('detects duplicate message IDs and skips processing', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'New ticket',
        bodyText: 'Body text',
        bodyHtml: null,
        messageId: '<unique-msg-123@mail.example.com>',
    );

    $first = $service->process($message, 'mailgun');
    expect($first->status)->toBe('processed');

    // Second message with same ID but different messageId field to avoid unique constraint
    $message2 = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'New ticket',
        bodyText: 'Body text',
        bodyHtml: null,
        messageId: null, // Different message_id for logging, but check inReplyTo
        inReplyTo: '<unique-msg-123@mail.example.com>',
    );

    $second = $service->process($message2, 'mailgun');
    expect($second->status)->toBe('processed');

    // Should have used the existing ticket (reply, not new ticket)
    expect($second->ticket_id)->toBe($first->ticket_id);
    expect($second->reply_id)->not->toBeNull();
});

it('logs inbound email record even on failure', function () {
    // Force a failure by using invalid config
    config(['escalated.mode' => 'cloud']);
    config(['escalated.hosted.api_url' => 'http://invalid-url-that-will-fail']);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Test',
        bodyText: 'Body',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    // Should have an inbound email record regardless of processing outcome
    expect(InboundEmail::count())->toBeGreaterThanOrEqual(1);
    expect($inbound->from_email)->toBe('customer@example.com');
    expect($inbound->adapter)->toBe('mailgun');
});

it('uses sanitized html body when text body is empty', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@unknown.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'HTML only email',
        bodyText: null,
        bodyHtml: '<p>Hello <b>world</b></p>',
    );

    $inbound = $service->process($message, 'postmark');

    $ticket = Ticket::find($inbound->ticket_id);
    // Sanitized HTML preserves safe tags like <p> and <b>
    expect($ticket->description)->toBe('<p>Hello <b>world</b></p>');
});

it('strips dangerous tags from html body', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@unknown.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'XSS email',
        bodyText: null,
        bodyHtml: '<p>Hello</p><script>alert("xss")</script><img src=x onerror="alert(1)">',
    );

    $inbound = $service->process($message, 'postmark');

    $ticket = Ticket::find($inbound->ticket_id);
    // Script tags and event handlers must be stripped
    expect($ticket->description)->not->toContain('<script>');
    expect($ticket->description)->not->toContain('onerror');
    expect($ticket->description)->toContain('<p>Hello</p>');
});

it('sanitizes subject by removing RE/FW prefixes', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@unknown.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'RE: Important request',
        bodyText: 'Some body.',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    $ticket = Ticket::find($inbound->ticket_id);
    expect($ticket->subject)->toBe('Important request');
});

it('derives guest name from email when no name provided', function () {
    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'john.doe@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Help me',
        bodyText: 'Please help.',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    $ticket = Ticket::find($inbound->ticket_id);
    expect($ticket->guest_name)->toBe('John Doe');
});

it('finds ticket by canonical In-Reply-To Message-ID via MessageIdUtil', function () {
    // No InboundEmail row — this is the cold-start path where the
    // reply hits us first. Parsing the ticket id out of the canonical
    // Message-ID format lets us route without database lookup.
    $ticket = Ticket::factory()->create(['guest_email' => 'nobody@example.com']);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'RE: ticket',
        bodyText: 'Follow up.',
        bodyHtml: null,
        inReplyTo: "<ticket-{$ticket->id}@support.example.com>",
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->ticket_id)->toBe($ticket->id);
});

it('finds ticket by canonical References header via MessageIdUtil', function () {
    $ticket = Ticket::factory()->create(['guest_email' => 'nobody@example.com']);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'RE: ticket',
        bodyText: 'Follow up.',
        bodyHtml: null,
        references: "<unrelated@mail.com> <ticket-{$ticket->id}@support.example.com>",
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->ticket_id)->toBe($ticket->id);
});

it('finds ticket by signed Reply-To when inbound_secret is configured', function () {
    config(['escalated.email.inbound_secret' => 'test-secret']);
    config(['escalated.email.domain' => 'support.example.com']);
    $ticket = Ticket::factory()->create(['guest_email' => 'customer@example.com']);

    $replyTo = MessageIdUtil::buildReplyTo(
        $ticket->id,
        'test-secret',
        'support.example.com'
    );

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: null,
        toEmail: $replyTo, // this is what the customer's client sends to
        subject: 'My issue',
        bodyText: 'Another message.',
        bodyHtml: null,
        // No In-Reply-To / References — clients stripped them. The
        // signed Reply-To is the safety net.
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->ticket_id)->toBe($ticket->id);
});

it('rejects a forged Reply-To signature', function () {
    config(['escalated.email.inbound_secret' => 'real-secret']);
    config(['escalated.email.domain' => 'support.example.com']);
    $ticket = Ticket::factory()->create();

    // Signed with a DIFFERENT secret — should not verify.
    $forged = MessageIdUtil::buildReplyTo(
        $ticket->id,
        'wrong-secret',
        'support.example.com'
    );

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'attacker@example.com',
        fromName: null,
        toEmail: $forged,
        subject: 'Try to take over ticket',
        bodyText: 'injected content.',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'mailgun');

    // Not routed to the ticket — falls through to new-ticket creation.
    expect($inbound->ticket_id)->not->toBe($ticket->id);
});

it('finds ticket by In-Reply-To header', function () {
    // Create a ticket and record its inbound email with a message ID
    $ticket = Ticket::factory()->create(['guest_email' => 'nobody@example.com']);
    InboundEmail::create([
        'message_id' => '<original-msg@example.com>',
        'from_email' => 'support@example.com',
        'to_email' => 'customer@example.com',
        'subject' => 'Ticket created',
        'status' => 'processed',
        'adapter' => 'mailgun',
        'ticket_id' => $ticket->id,
    ]);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'nobody@example.com',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'RE: Ticket created',
        bodyText: 'Follow up.',
        bodyHtml: null,
        inReplyTo: '<original-msg@example.com>',
    );

    $inbound = $service->process($message, 'mailgun');

    expect($inbound->ticket_id)->toBe($ticket->id);
    expect($inbound->reply_id)->not->toBeNull();
});

it('routes inbound guest ticket to configured host user when guest_user mode is set', function () {
    $host_user = $this->createTestUser(['email' => 'support_bot@example.com']);
    EscalatedSettings::set('guest_policy_mode', 'guest_user');
    EscalatedSettings::set('guest_policy_user_id', (string) $host_user->id);

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'stranger@unknown.com',
        fromName: 'Stranger',
        toEmail: 'support@example.com',
        subject: 'Question',
        bodyText: 'Body',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'postmark');
    $ticket = Ticket::find($inbound->ticket_id);

    expect((int) $ticket->requester_id)->toBe($host_user->id);
    expect($ticket->requester_type)->toBe(config('escalated.user_model', 'App\Models\User'));
    // guest_email is still recorded so agents see who submitted:
    expect($ticket->guest_email)->toBe('stranger@unknown.com');
});

it('falls through to unassigned behavior when guest_user mode has zero user id', function () {
    EscalatedSettings::set('guest_policy_mode', 'guest_user');
    EscalatedSettings::set('guest_policy_user_id', '0');

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'stranger@unknown.com',
        fromName: 'Stranger',
        toEmail: 'support@example.com',
        subject: 'Question',
        bodyText: 'Body',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'postmark');
    $ticket = Ticket::find($inbound->ticket_id);

    expect($ticket->requester_id)->toBeNull();
    expect($ticket->guest_email)->toBe('stranger@unknown.com');
    expect($ticket->guest_token)->not->toBeNull();
});

it('uses unassigned ticket path in prompt_signup mode (signup invite is separate)', function () {
    EscalatedSettings::set('guest_policy_mode', 'prompt_signup');

    $service = app(InboundEmailService::class);
    $message = new InboundMessage(
        fromEmail: 'stranger@unknown.com',
        fromName: 'Stranger',
        toEmail: 'support@example.com',
        subject: 'Question',
        bodyText: 'Body',
        bodyHtml: null,
    );

    $inbound = $service->process($message, 'postmark');
    $ticket = Ticket::find($inbound->ticket_id);

    expect($ticket->requester_id)->toBeNull();
    expect($ticket->guest_email)->toBe('stranger@unknown.com');
});

it('opens a new ticket instead of replying when a stranger quotes a ticket reference in the subject', function () {
    $ticket = Ticket::factory()->create([
        'reference' => 'ESC-07001',
        'guest_email' => 'owner@example.com',
    ]);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'stranger@example.net',
        fromName: 'Stranger',
        toEmail: 'support@example.com',
        subject: 'RE: [ESC-07001] Your order',
        bodyText: 'Injected reply.',
        bodyHtml: null,
    ), 'mailgun');

    expect($inbound->status)->toBe('processed')
        ->and($inbound->ticket_id)->not->toBe($ticket->id)
        ->and($inbound->reply_id)->toBeNull()
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Ticket::find($inbound->ticket_id)->guest_email)->toBe('stranger@example.net');
});

it('does not reopen a closed ticket for a stranger who threads onto it', function () {
    $ticket = Ticket::factory()->closed()->create(['guest_email' => 'owner@example.com']);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'stranger@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: "RE: [{$ticket->reference}] Closed",
        bodyText: 'Reopen this.',
        bodyHtml: null,
        inReplyTo: "<ticket-{$ticket->id}@support.example.com>",
    ), 'mailgun');

    expect($inbound->ticket_id)->not->toBe($ticket->id)
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Closed)
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('never posts as an agent because the From header names one', function () {
    config(['escalated.email.inbound_secret' => 'test-secret']);
    config(['escalated.email.domain' => 'support.example.com']);
    $agent = $this->createAgent(['email' => 'agent@example.com']);
    $ticket = Ticket::factory()->create(['guest_email' => 'owner@example.com']);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'agent@example.com',
        fromName: 'Agent',
        toEmail: MessageIdUtil::buildReplyTo($ticket->id, 'test-secret', 'support.example.com'),
        subject: "RE: [{$ticket->reference}] Update",
        bodyText: 'Refund approved.',
        bodyHtml: null,
        inReplyTo: "<ticket-{$ticket->id}@support.example.com>",
    ), 'mailgun');

    expect($inbound->ticket_id)->not->toBe($ticket->id)
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Reply::where('author_id', $agent->id)->count())->toBe(0);
});

it('requires the signed Reply-To once an inbound secret is configured', function () {
    config(['escalated.email.inbound_secret' => 'test-secret']);
    config(['escalated.email.domain' => 'support.example.com']);
    $ticket = Ticket::factory()->create(['guest_email' => 'owner@example.com']);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'owner@example.com',
        fromName: null,
        toEmail: 'support@support.example.com',
        subject: "RE: [{$ticket->reference}] Question",
        bodyText: 'Unsigned follow-up.',
        bodyHtml: null,
        inReplyTo: "<ticket-{$ticket->id}@support.example.com>",
    ), 'mailgun');

    expect($inbound->ticket_id)->not->toBe($ticket->id)
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('accepts a signed reply from the requester and reopens the ticket as the requester', function () {
    config(['escalated.email.inbound_secret' => 'test-secret']);
    config(['escalated.email.domain' => 'support.example.com']);
    $user = $this->createTestUser(['email' => 'owner@example.com']);
    $ticket = Ticket::factory()->resolved()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'Owner@Example.com',
        fromName: null,
        toEmail: MessageIdUtil::buildReplyTo($ticket->id, 'test-secret', 'support.example.com'),
        subject: 'RE: Question',
        bodyText: 'Still broken.',
        bodyHtml: null,
        inReplyTo: "<ticket-{$ticket->id}@support.example.com>",
    ), 'mailgun');

    $reply = Reply::find($inbound->reply_id);
    expect($inbound->ticket_id)->toBe($ticket->id)
        ->and((string) $reply->author_id)->toBe((string) $user->id)
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Reopened);
});

it('stores attachments on a new ticket opened by a registered user', function () {
    Storage::fake('local');
    $user = $this->createTestUser(['email' => 'customer@example.com']);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'Invoice attached',
        bodyText: 'See the invoice.',
        bodyHtml: null,
        attachments: [['filename' => 'invoice.pdf', 'content' => 'pdf bytes', 'contentType' => 'application/pdf', 'size' => 9]],
    ), 'mailgun');

    $ticket = Ticket::find($inbound->ticket_id);
    expect($inbound->status)->toBe('processed')
        ->and((string) $ticket->requester_id)->toBe((string) $user->id)
        ->and($ticket->attachments()->count())->toBe(1)
        ->and($ticket->attachments()->first()->original_filename)->toBe('invoice.pdf');
});

it('ignores an out-of-office reply instead of reopening a resolved ticket', function (array $headers) {
    $user = $this->createTestUser(['email' => 'customer@example.com']);
    $ticket = Ticket::factory()->resolved()->create([
        'reference' => 'ESC-00042',
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->id,
    ]);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.com',
        fromName: 'Customer',
        toEmail: 'support@example.com',
        subject: 'Out of office: [ESC-00042] Your ticket was resolved',
        bodyText: 'I am away until Monday.',
        bodyHtml: null,
        headers: $headers,
    ), 'mailgun');

    expect($inbound->status)->toBe('ignored')
        ->and($inbound->ticket_id)->toBeNull()
        ->and($inbound->reply_id)->toBeNull()
        ->and(Reply::where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Ticket::count())->toBe(1)
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Resolved);
})->with([
    'Auto-Submitted auto-replied' => [['Auto-Submitted' => 'auto-replied']],
    'Auto-Submitted lower-case name' => [['auto-submitted' => 'auto-generated']],
    'Precedence bulk' => [['Precedence' => 'bulk']],
    'Precedence auto_reply' => [['Precedence' => 'auto_reply']],
    'X-Autoreply' => [['X-Autoreply' => 'yes']],
    'X-Autorespond' => [['X-Autorespond' => 'Out of office']],
]);

it('does not open a ticket for an auto-generated message from a stranger', function () {
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'mailer-daemon@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Automatic reply',
        bodyText: 'Thanks for your message.',
        bodyHtml: null,
        headers: ['Auto-Submitted' => 'auto-replied'],
    ), 'postmark');

    expect($inbound->status)->toBe('ignored')
        ->and(Ticket::count())->toBe(0);
});

it('processes mail that is explicitly not auto-submitted', function () {
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Real question',
        bodyText: 'Hello?',
        bodyHtml: null,
        headers: ['Auto-Submitted' => 'no', 'Precedence' => 'normal'],
    ), 'postmark');

    expect($inbound->status)->toBe('processed')
        ->and(Ticket::count())->toBe(1);
});

it('opens a ticket for a person writing through a mailing list', function () {
    // Google Groups and list forwarders add Precedence: list to every message.
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Order question',
        bodyText: 'Where is my order?',
        bodyHtml: null,
        headers: ['Precedence' => 'list', 'List-Id' => '<support.example.com>'],
    ), 'mailgun');

    expect($inbound->status)->toBe('processed')
        ->and(Ticket::count())->toBe(1);
});

it('opens separate tickets for distinct deliveries with an empty message id', function () {
    $service = app(InboundEmailService::class);
    foreach (['First question', 'Second question'] as $subject) {
        $service->process(new InboundMessage(
            fromEmail: 'customer@example.net',
            fromName: null,
            toEmail: 'support@example.com',
            subject: $subject,
            bodyText: 'Can you help?',
            bodyHtml: null,
            messageId: '',
        ), 'mailgun');
    }

    expect(Ticket::count())->toBe(2)
        ->and(InboundEmail::whereNull('message_id')->count())->toBe(2);
});

it('skips a provider retry of a message that is still being processed', function () {
    $message = new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Order missing',
        bodyText: 'Where is it?',
        bodyHtml: null,
        messageId: '<retry-1@mail.example.net>',
    );
    $pending = InboundEmail::create([
        'message_id' => '<retry-1@mail.example.net>',
        'from_email' => 'customer@example.net',
        'to_email' => 'support@example.com',
        'subject' => 'Order missing',
        'status' => 'pending',
        'adapter' => 'mailgun',
    ]);

    $retry = app(InboundEmailService::class)->process($message, 'mailgun');

    expect($retry->id)->toBe($pending->id)
        ->and(Ticket::count())->toBe(0)
        ->and(InboundEmail::count())->toBe(1);
});

it('skips a provider retry of a message that was already processed', function () {
    $message = new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Order missing',
        bodyText: 'Where is it?',
        bodyHtml: null,
        messageId: '<retry-2@mail.example.net>',
    );
    $service = app(InboundEmailService::class);

    $first = $service->process($message, 'mailgun');
    $retry = $service->process($message, 'mailgun');

    expect($first->status)->toBe('processed')
        ->and($retry->id)->toBe($first->id)
        ->and(Ticket::count())->toBe(1)
        ->and(InboundEmail::count())->toBe(1);
});

it('reprocesses a provider retry of a message that failed', function () {
    $message = new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Order missing',
        bodyText: 'Where is it?',
        bodyHtml: null,
        messageId: '<retry-3@mail.example.net>',
    );
    $failed = InboundEmail::create([
        'message_id' => '<retry-3@mail.example.net>',
        'from_email' => 'customer@example.net',
        'to_email' => 'support@example.com',
        'subject' => 'Order missing',
        'status' => 'failed',
        'error_message' => 'Database went away',
        'adapter' => 'mailgun',
    ]);

    $retry = app(InboundEmailService::class)->process($message, 'mailgun');

    expect($retry->id)->toBe($failed->id)
        ->and($retry->status)->toBe('processed')
        ->and($retry->error_message)->toBeNull()
        ->and($retry->ticket_id)->not->toBeNull()
        ->and(Ticket::count())->toBe(1);
});

it('does not open a second ticket when retrying a message whose ticket was already created', function () {
    $message = new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Parcel damage',
        bodyText: 'Photo attached',
        bodyHtml: null,
        messageId: '<retry-4@mail.example.net>',
        attachments: [['filename' => 'parcel.jpg', 'content' => 'parcel bytes', 'contentType' => 'image/jpeg']],
    );
    $broken = Mockery::mock(Storage::fake('local'));
    $broken->shouldReceive('put')->andReturn(false);
    Storage::set('local', $broken);
    $service = app(InboundEmailService::class);

    $first = $service->process($message, 'mailgun');
    expect($first->status)->toBe('failed')->and($first->ticket_id)->not->toBeNull();

    Storage::fake('local');
    $retry = $service->process($message, 'mailgun');

    expect($retry->id)->toBe($first->id)
        ->and($retry->ticket_id)->toBe($first->ticket_id)
        ->and(Ticket::count())->toBe(1)
        ->and(InboundEmail::count())->toBe(1);
});

it('opens a guest ticket without an address when the sender is not identified', function () {
    $this->createTestUser(['email' => 'staff@example.com']);

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: '', fromName: 'staff@example.com, jane@example.org', toEmail: 'support@example.com',
        subject: 'Hi', bodyText: 'Hello', bodyHtml: null,
    ));

    expect($inbound->status)->toBe('processed')
        ->and($inbound->ticket->requester_type)->toBeNull()
        ->and($inbound->ticket->guest_name)->toBe('staff@example.com, jane@example.org')
        ->and($inbound->ticket->guestNotificationEmail())->toBeNull();
});

it('stores an HTML body with formatting only', function () {
    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'jane@example.org', fromName: null, toEmail: 'support@example.com', subject: 'Hi', bodyText: null,
        bodyHtml: '<p>Grüße</p><img src="x"onerror="a()"><a href="java&#115;cript:a()">x</a>',
    ));

    expect($inbound->body_html)->toBe('<p>Grüße</p><img><a>x</a>');
});

it('takes over a message left pending for more than ten minutes', function () {
    $pending = InboundEmail::create([
        'message_id' => '<retry-5@mail.example.net>',
        'from_email' => 'customer@example.net',
        'to_email' => 'support@example.com',
        'subject' => 'Order missing',
        'status' => 'pending',
        'adapter' => 'mailgun',
    ]);

    $this->travel(11)->minutes();

    $retry = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.net',
        fromName: null,
        toEmail: 'support@example.com',
        subject: 'Order missing',
        bodyText: 'Where is it?',
        bodyHtml: null,
        messageId: '<retry-5@mail.example.net>',
    ), 'mailgun');

    expect($retry->id)->toBe($pending->id)
        ->and($retry->status)->toBe('processed')
        ->and($retry->ticket_id)->not->toBeNull()
        ->and(Ticket::count())->toBe(1);
});

it('opens a guest ticket when the matching account has not verified its address', function () {
    config(['escalated.user_model' => VerifiableTestUser::class]);
    $user = VerifiableTestUser::create(['name' => 'Unverified', 'email' => 'customer@example.com', 'password' => 'x']);
    $send = fn (string $subject) => Ticket::find(app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.com', fromName: 'Customer', toEmail: 'support@example.com',
        subject: $subject, bodyText: 'Body', bodyHtml: null,
    ), 'mailgun')->ticket_id);

    $guest = $send('Before verification');
    expect($guest->requester_id)->toBeNull()->and($guest->guest_email)->toBe('customer@example.com');

    $user->forceFill(['email_verified_at' => now()])->save();
    expect($send('After verification')->requester_id)->toBe($user->id);
});

it('opens a guest ticket for a threaded reply when the requester has not verified their address', function (?string $guestEmail) {
    config(['escalated.user_model' => VerifiableTestUser::class]);
    $user = VerifiableTestUser::create(['name' => 'Unverified', 'email' => 'customer@example.com', 'password' => 'x']);
    $ticket = Ticket::factory()->create([
        'reference' => null, 'requester_type' => $user->getMorphClass(), 'requester_id' => $user->id, 'guest_email' => $guestEmail,
    ]);
    $send = fn () => app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'customer@example.com', fromName: 'Customer', toEmail: 'support@example.com',
        subject: "RE: [{$ticket->reference}] Update", bodyText: 'Body', bodyHtml: null,
    ), 'mailgun');

    $inbound = $send();
    expect($inbound->ticket_id)->not->toBe($ticket->id)
        ->and(Ticket::find($inbound->ticket_id)->guest_email)->toBe('customer@example.com')
        ->and(Reply::count())->toBe(0);

    $user->forceFill(['email_verified_at' => now()])->save();
    $inbound = $send();
    expect($inbound->ticket_id)->toBe($ticket->id)
        ->and((int) Reply::find($inbound->reply_id)->author_id)->toBe($guestEmail ? 0 : $user->id);
})->with(['from an account' => null, 'from a signed-in widget visitor' => 'customer@example.com']);

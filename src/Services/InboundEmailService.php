<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Mail\HtmlSanitizer;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Mail\QuotedReply;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\AgentEmailReplyRejectedNotification;
use Escalated\Laravel\Support\InboundEmailSettings;
use Escalated\Laravel\Support\StaffAccess;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class InboundEmailService
{
    /*
     * Why an agent's emailed reply was refused. Stored on the inbound
     * email (status "rejected", reason in error_message). The first two
     * never send a notice: the address was forged or names nobody, so
     * there is no one trustworthy to tell.
     */
    public const REJECT_INVALID_ADDRESS = 'invalid_address';

    public const REJECT_UNKNOWN_USER = 'unknown_user';

    public const REJECT_TICKET_NOT_FOUND = 'ticket_not_found';

    public const REJECT_SENDER_MISMATCH = 'sender_mismatch';

    public const REJECT_NO_ACCESS = 'no_access';

    public const REJECT_DOMAIN_NOT_ALLOWED = 'domain_not_allowed';

    public const REJECT_NOT_AUTHENTICATED = 'not_authenticated';

    /** Header-based sender results, but no trusted authserv-id configured. */
    public const REJECT_AUTHENTICATION_NOT_CONFIGURED = 'authentication_not_configured';

    public const REJECT_EMPTY_BODY = 'empty_body';

    protected const SILENT_REJECTIONS = [self::REJECT_INVALID_ADDRESS, self::REJECT_UNKNOWN_USER];

    /** Rejection notices one staff member can receive per hour. */
    protected const REJECTION_NOTICES_PER_HOUR = 3;

    /** First line that turns an agent's emailed reply into an internal note. */
    public const NOTE_COMMAND = '#note';

    public function __construct(
        protected TicketService $ticketService,
        protected AttachmentService $attachmentService,
    ) {}

    /**
     * Process a normalized inbound email message.
     * Called by all adapters after normalizing their payload.
     */
    public function process(InboundMessage $message, string $adapter = 'unknown'): InboundEmail
    {
        // 1. Log the inbound email. A provider retry of a Message-ID we
        // already hold gets the earlier record back instead of a second
        // ticket, unless that attempt failed or stalled before creating one.
        [$inboundEmail, $claimed] = $this->logInboundEmail($message, $adapter);

        if (! $claimed) {
            Log::info('Escalated: Duplicate inbound email skipped.', ['message_id' => $message->messageId]);

            return $inboundEmail;
        }

        try {
            // Skip SNS subscription confirmations
            if ($message->fromEmail === 'sns-confirmation@amazonaws.com') {
                $inboundEmail->markProcessed();

                return $inboundEmail;
            }

            // Out-of-office replies, autoresponders and bulk mail must not
            // open tickets or reopen resolved ones: the reopen would send
            // another notification and start a mail loop.
            if ($this->isAutoReply($message)) {
                $inboundEmail->markIgnored();
                Log::info('Escalated: Auto-reply inbound email ignored.', ['inbound_email_id' => $inboundEmail->id]);

                return $inboundEmail;
            }

            // 2. A reply sent to a staff member's own Reply-To (agent reply
            // by email). Handled completely here: it either posts on the
            // ticket as that staff member or is rejected, and never opens a
            // ticket.
            $agentAddress = $this->agentReplyAddress($message);
            if ($agentAddress !== null) {
                $this->processAgentReply($message, $agentAddress, $inboundEmail);

                return $inboundEmail;
            }

            // 3. Check if this is a reply to an existing ticket. A thread
            // match alone is not enough: the sender must also be the
            // ticket's requester, and the author is always taken from the
            // ticket, never from the unauthenticated From header.
            $existingTicket = $this->findTicketByEmail($message);
            $author = $existingTicket ? $this->resolveReplyAuthor($existingTicket, $message) : false;

            if ($existingTicket && $author !== false) {
                // 4. Reply to existing ticket as its requester
                $reply = $this->addReplyToTicket($existingTicket, $message, $author, $inboundEmail);
                $inboundEmail->markProcessed($existingTicket->id, $reply->id);
            } else {
                if ($existingTicket) {
                    Log::info('Escalated: Inbound email matched a ticket thread but not its requester; opening a new ticket.', [
                        'inbound_email_id' => $inboundEmail->id,
                        'ticket_id' => $existingTicket->id,
                    ]);
                }

                // 5. Create new ticket
                $ticket = $this->createNewTicket($message, $this->findUserByEmail($message->fromEmail), $inboundEmail);
                $inboundEmail->markProcessed($ticket->id);
            }

            return $inboundEmail;
        } catch (\Throwable $e) {
            $inboundEmail->markFailed($e->getMessage());
            Log::error('Escalated: Failed to process inbound email.', [
                'inbound_email_id' => $inboundEmail->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $inboundEmail;
        }
    }

    /**
     * Find an existing ticket that this email is replying to.
     *
     * Resolution order (first match wins):
     *   1. In-Reply-To header parsed via MessageIdUtil — the reply is
     *      threading off a Message-ID we issued.
     *   2. References header, each id parsed in order.
     *   3. Signed Reply-To on the recipient address (`reply+{id}.{hmac8}@...`)
     *      — verified with MessageIdUtil::verifyReplyTo, which rules out
     *      forgery. This is the survive-through-client path: even when
     *      clients strip our threading headers, the Reply-To we set on
     *      outbound carries ticket identity.
     *   4. Subject line `[ESC-00001]` reference pattern (historical).
     *   5. In-Reply-To / References looked up in the InboundEmail table
     *      (relies on the receiving mail server storing Message-IDs we
     *      issued in the past — weaker than #1 but covers legacy).
     *
     * Message-IDs and ticket references are guessable, so once an
     * inbound secret is configured (and outbound mail therefore carries
     * the signed Reply-To) only path 3 is accepted. Without a secret the
     * unsigned paths remain, and {@see resolveReplyAuthor()} still
     * requires the sender to be the ticket's requester.
     */
    protected function findTicketByEmail(InboundMessage $message): ?Ticket
    {
        $secret = (string) config('escalated.email.inbound_secret', '');
        if ($secret !== '') {
            $verified = MessageIdUtil::verifyReplyTo($message->toEmail, $secret);

            return $verified !== null ? Ticket::find($verified) : null;
        }

        // 1/2. Parse our own Message-IDs out of In-Reply-To / References.
        foreach ($this->candidateHeaderMessageIds($message) as $raw) {
            $ticketId = MessageIdUtil::parseTicketIdFromMessageId($raw);
            if ($ticketId !== null) {
                $ticket = Ticket::find($ticketId);
                if ($ticket) {
                    return $ticket;
                }
            }
        }

        // 3. The signed Reply-To path is handled above.

        // 4. Subject line reference pattern.
        $prefix = EscalatedSettings::get('ticket_reference_prefix', 'ESC');
        $pattern = '/\[('.preg_quote($prefix, '/').'-\d+)\]/';

        if (preg_match($pattern, $message->subject, $matches)) {
            $ticket = Ticket::where('reference', $matches[1])->first();
            if ($ticket) {
                return $ticket;
            }
        }

        // 5. Legacy fallback: look up by any header id stored in InboundEmail.
        $headerMessageIds = $this->candidateHeaderMessageIds($message);
        if (! empty($headerMessageIds)) {
            $relatedEmail = InboundEmail::whereIn('message_id', $headerMessageIds)
                ->whereNotNull('ticket_id')
                ->where('status', 'processed')
                ->latest()
                ->first();

            if ($relatedEmail) {
                return Ticket::find($relatedEmail->ticket_id);
            }
        }

        return null;
    }

    /**
     * Return every candidate Message-ID in the inbound headers, in
     * the order the mail client sent them. The first entry in References
     * is the oldest ancestor; In-Reply-To is the immediate parent.
     *
     * @return array<string>
     */
    protected function candidateHeaderMessageIds(InboundMessage $message): array
    {
        $ids = [];
        if (! empty($message->inReplyTo)) {
            $ids[] = $message->inReplyTo;
        }
        if (! empty($message->references)) {
            $refs = preg_split('/\s+/', $message->references) ?: [];
            foreach ($refs as $ref) {
                $ref = trim($ref);
                if ($ref !== '') {
                    $ids[] = $ref;
                }
            }
        }

        return $ids;
    }

    /**
     * Decide who a threaded inbound email may post as.
     *
     * Returns the requester (a Ticketable user, or null for a guest reply)
     * when the From address is the ticket's guest email or its requester's
     * email, and false when the sender is anyone else. Staff identity is
     * never derived from the From header: an agent replying by email is
     * not the requester, so the message becomes a new ticket instead. So
     * does mail from a requester who must verify their address and has not.
     */
    protected function resolveReplyAuthor(Ticket $ticket, InboundMessage $message): Ticketable|false|null
    {
        $sender = $this->normalizeEmail($message->fromEmail);
        if ($sender === '') {
            return false;
        }

        $requester = $ticket->requester_type !== null ? $ticket->requester : null;
        $fromRequester = $requester instanceof Ticketable
            && $this->normalizeEmail((string) ($requester->email ?? '')) === $sender;
        // Before the guest email, which a signed-in widget visitor's ticket has too.
        if ($fromRequester && $this->addressUnverified($requester)) {
            return false;
        }

        if ($ticket->guest_email !== null && $this->normalizeEmail($ticket->guest_email) === $sender) {
            return null;
        }

        return $fromRequester ? $requester : false;
    }

    /**
     * Whether the message was sent automatically rather than by a person.
     *
     * Checks Auto-Submitted (RFC 3834: anything but "no"), Precedence
     * (bulk, junk, auto_reply) and the X-Autoreply / X-Autorespond
     * headers older autoresponders set instead. Header names are matched
     * case-insensitively. Precedence: list is not enough on its own:
     * Google Groups and list forwarders add it to every message, so a
     * support address behind one would drop real tickets.
     */
    protected function isAutoReply(InboundMessage $message): bool
    {
        $headers = array_change_key_case($message->headers, CASE_LOWER);
        $header = fn (string $name): string => is_scalar($headers[$name] ?? null) ? strtolower(trim((string) $headers[$name])) : '';

        $autoSubmitted = trim(strtok($header('auto-submitted'), ';') ?: '');
        if ($autoSubmitted !== '' && $autoSubmitted !== 'no') {
            return true;
        }

        if (in_array($header('precedence'), ['bulk', 'junk', 'auto_reply'], true)) {
            return true;
        }

        return $header('x-autoreply') !== '' || $header('x-autorespond') !== '';
    }

    protected function normalizeEmail(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /**
     * Reserve agent addresses even after the feature is turned off. A reply
     * to an old notification must never become a requester ticket.
     */
    protected function agentReplyAddress(InboundMessage $message): ?string
    {
        foreach ($message->recipientAddresses() as $address) {
            if (MessageIdUtil::isAgentReplyTo($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * Post a staff member's emailed reply on the ticket, or reject it.
     *
     * Identity comes from the signed address alone. Every one of these must
     * hold, in this order, or the message is rejected with the reason shown:
     *
     *   1. the address MAC verifies                  invalid_address (no notice)
     *   2. the user it names exists                  unknown_user (no notice)
     *   3. the ticket it names exists                ticket_not_found
     *   4. From equals the user's stored email       sender_mismatch
     *   5. the user is staff and may reply to the
     *      ticket (department / account scoping)     no_access
     *   6. From's domain is allowed, when a list is
     *      set (agent_replies.allowed_domains)       domain_not_allowed
     *   7. sender authentication passes, when
     *      agent_replies.require_authentication      not_authenticated, or
     *      (header results with no trusted
     *      authserv-id configured)                   authentication_not_configured
     *   8. text is left after cutting quoted history empty_body
     *
     * A first line of exactly "#note" makes it an internal note. With roles
     * and permissions on, a reply needs reply.create and a note
     * reply.create_internal (no_access without it).
     */
    protected function processAgentReply(InboundMessage $message, string $address, InboundEmail $inboundEmail): void
    {
        $verified = MessageIdUtil::verifyAgentReplyTo($address, (string) config('escalated.email.inbound_secret', ''));
        if ($verified === null || ! InboundEmailSettings::agentRepliesEnabled()) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_INVALID_ADDRESS);

            return;
        }
        [$ticketId, $userId] = $verified;

        $agent = Escalated::findUser($userId);
        if (! $agent instanceof Ticketable || ! $agent instanceof Model) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_UNKNOWN_USER, ticketId: $ticketId);

            return;
        }

        $ticket = Ticket::find($ticketId);
        if (! $ticket) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_TICKET_NOT_FOUND, $agent, ticketId: $ticketId);

            return;
        }

        $storedEmail = $this->normalizeEmail((string) ($agent->email ?? ''));
        if ($storedEmail === '' || $this->normalizeEmail($message->fromEmail) !== $storedEmail) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_SENDER_MISMATCH, $agent, $ticket);

            return;
        }

        if (! StaffAccess::isStaff($agent) || ! Gate::forUser($agent)->allows('reply', $ticket)) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_NO_ACCESS, $agent, $ticket);

            return;
        }

        $allowedDomains = InboundEmailSettings::agentRepliesAllowedDomains();
        if ($allowedDomains !== [] && ! in_array($message->fromDomain(), $allowedDomains, true)) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_DOMAIN_NOT_ALLOWED, $agent, $ticket);

            return;
        }

        if (InboundEmailSettings::agentRepliesRequireAuthentication()) {
            $result = SenderAuthentication::evaluate($message->authentication, $message->fromDomain(), InboundEmailSettings::trustedAuthservIds());
            if ($result !== SenderAuthentication::RESULT_PASS) {
                $this->rejectAgentReply($inboundEmail, $result === SenderAuthentication::RESULT_NOT_CONFIGURED
                    ? self::REJECT_AUTHENTICATION_NOT_CONFIGURED
                    : self::REJECT_NOT_AUTHENTICATED, $agent, $ticket);

                return;
            }
        }

        [$body, $isNote] = $this->agentReplyBody($message);
        if (trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            $this->rejectAgentReply($inboundEmail, self::REJECT_EMPTY_BODY, $agent, $ticket);

            return;
        }

        // The policy does not read role permissions; the panel's routes do.
        if (! CheckPermission::allows($agent->getKey(), $isNote ? 'reply.create_internal' : 'reply.create')) {
            $this->rejectAgentReply($inboundEmail, self::REJECT_NO_ACCESS, $agent, $ticket);

            return;
        }

        // Through TicketService, so ReplyCreated fires and the customer is
        // mailed exactly as for a reply typed in the app. A note fires
        // InternalNoteAdded instead and mails no customer.
        $reply = $isNote
            ? $this->ticketService->addNote($ticket, $agent, $body)
            : $this->ticketService->reply($ticket, $agent, $body);

        $inboundEmail->update(['ticket_id' => $ticket->id, 'reply_id' => $reply->id]);
        $this->storeInboundAttachments($reply, $message->attachments);

        if (! $isNote) {
            $this->reopenAfterReply($ticket, 'agent', $agent);
        }

        $inboundEmail->markProcessed($ticket->id, $reply->id);
        Log::info('Escalated: Agent email reply posted.', [
            'inbound_email_id' => $inboundEmail->id,
            'ticket_id' => $ticket->id,
            'reply_id' => $reply->id,
            'internal_note' => $isNote,
        ]);
    }

    /**
     * The text to post for an agent's emailed reply, with quoted history
     * cut, and whether it is an internal note.
     *
     * @return array{0: string, 1: bool}
     */
    protected function agentReplyBody(InboundMessage $message): array
    {
        if (! empty($message->bodyText)) {
            return $this->extractNoteCommand(QuotedReply::stripText($message->bodyText, keepWholeIfEmpty: false));
        }

        if (! empty($message->bodyHtml)) {
            $html = QuotedReply::stripHtml($message->bodyHtml, keepWholeIfEmpty: false);
            [$html, $isNote] = $this->extractNoteCommandFromHtml($html);

            return [$this->sanitizeHtml($html) ?? '', $isNote];
        }

        return ['', false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    protected function extractNoteCommand(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (strcasecmp(trim($line), self::NOTE_COMMAND) !== 0) {
                return [$text, false];
            }
            unset($lines[$index]);

            return [trim(implode("\n", $lines)), true];
        }

        return [$text, false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    protected function extractNoteCommandFromHtml(string $html): array
    {
        $plain = preg_replace('/<br\s*\/?>|<\/(p|div|li|h[1-6])>/i', "\n", $html);
        $plain = html_entity_decode(strip_tags((string) $plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        [, $isNote] = $this->extractNoteCommand($plain);
        if (! $isNote) {
            return [$html, false];
        }

        return [(string) preg_replace('/'.preg_quote(self::NOTE_COMMAND, '/').'\s*(<br\s*\/?>)?/i', '', $html, 1), true];
    }

    /**
     * Mark an agent's emailed reply rejected, log it, and tell the staff
     * member at their stored address (rate-limited), unless the reason is
     * one that sends no notice or notices are turned off.
     */
    protected function rejectAgentReply(InboundEmail $inboundEmail, string $reason, ?Model $agent = null, ?Ticket $ticket = null, ?int $ticketId = null): void
    {
        $inboundEmail->markRejected($reason, $ticket?->id);
        Log::warning('Escalated: Agent email reply rejected.', [
            'inbound_email_id' => $inboundEmail->id,
            'reason' => $reason,
            'ticket_id' => $ticket?->id ?? $ticketId,
            'user_id' => $agent?->getKey(),
        ]);

        if ($agent === null || in_array($reason, self::SILENT_REJECTIONS, true) || ! InboundEmailSettings::agentRepliesNotifyOnRejection()) {
            return;
        }

        $storedEmail = trim((string) ($agent->email ?? ''));
        if ($storedEmail === '') {
            return;
        }

        $reference = $ticket?->reference ?? '#'.($ticketId ?? '?');
        $url = $ticket && $reason !== self::REJECT_NO_ACCESS
            ? url(config('escalated.routes.prefix').'/agent/tickets/'.$ticket->reference)
            : null;

        // A loop of rejections (a misconfigured forwarder, say) sends at
        // most a few notices an hour per person.
        $sent = RateLimiter::attempt(
            'escalated:agent-reply-rejected:'.$agent->getMorphClass().':'.$agent->getKey(),
            self::REJECTION_NOTICES_PER_HOUR,
            fn () => Notification::route('mail', $storedEmail)
                ->notify(new AgentEmailReplyRejectedNotification($reference, $reason, $url)),
            3600,
        );

        if ($sent === false) {
            Log::info('Escalated: Agent email reply rejection notice rate-limited.', [
                'inbound_email_id' => $inboundEmail->id,
                'user_id' => $agent->getKey(),
            ]);
        }
    }

    /**
     * Reopen a resolved or closed ticket after an emailed reply, as
     * inbound_email.reopen_on_reply says for this kind of reply:
     * always (resolved or closed), resolved_only, or never.
     *
     * @param  'requester'|'agent'  $kind
     */
    protected function reopenAfterReply(Ticket $ticket, string $kind, ?Ticketable $causer): void
    {
        $reopen = match (InboundEmailSettings::reopenOnReply($kind)) {
            InboundEmailSettings::REOPEN_ALWAYS => in_array($ticket->status, [TicketStatus::Resolved, TicketStatus::Closed], true),
            InboundEmailSettings::REOPEN_RESOLVED_ONLY => $ticket->status === TicketStatus::Resolved,
            default => false,
        };

        if (! $reopen) {
            return;
        }

        try {
            $this->ticketService->reopen($ticket, $causer);
        } catch (\InvalidArgumentException $e) {
            // Status transition not allowed — leave as-is
            Log::info('Escalated: Could not reopen ticket from inbound email reply.', [
                'ticket_id' => $ticket->id,
                'status' => $ticket->status->value,
            ]);
        }
    }

    protected function addressUnverified(mixed $user): bool
    {
        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    /**
     * Find an Eloquent user by email address using the configured user model.
     * A user who must verify their address and has not is no match: the mail
     * is handled as a guest's.
     */
    protected function findUserByEmail(string $email): ?Ticketable
    {
        if (trim($email) === '') {
            return null;
        }

        try {
            $user = Escalated::userQuery()->where('email', $email)->first();

            if ($this->addressUnverified($user)) {
                return null;
            }

            if ($user && $user instanceof Ticketable) {
                return $user;
            }
        } catch (\Throwable $e) {
            Log::warning('Escalated: Failed to look up user by email.', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Add a reply to an existing ticket from an inbound email.
     */
    protected function addReplyToTicket(Ticket $ticket, InboundMessage $message, ?Ticketable $user, ?InboundEmail $inboundEmail = null): Reply
    {
        $body = $this->getSanitizedBody($message, InboundEmailSettings::stripQuotedRequesterReplies());

        if ($user) {
            // Authenticated user reply — use the TicketService so events fire properly
            $reply = $this->ticketService->reply($ticket, $user, $body);
        } else {
            // Guest reply — create directly like GuestTicketController does
            $reply = new Reply;
            $reply->ticket_id = $ticket->id;
            $reply->author_type = null;
            $reply->author_id = null;
            $reply->body = $body;
            $reply->is_internal_note = false;
            $reply->type = 'reply';
            $reply->save();

            // ReplyCreated event is automatically dispatched by Reply::booted()
        }

        $inboundEmail?->update(['ticket_id' => $ticket->id, 'reply_id' => $reply->id]);

        // Handle attachments
        $this->storeInboundAttachments($reply, $message->attachments);

        // Reopen a resolved/closed ticket as reopen_on_reply.requester says
        // (default: always, as before).
        $this->reopenAfterReply($ticket, 'requester', $user);

        return $reply;
    }

    /**
     * Create a new ticket from an inbound email.
     *
     * The ticket is recorded on the inbound email as soon as it exists,
     * so a retry after a later failure (an attachment that cannot be
     * stored, say) does not open a second ticket.
     */
    protected function createNewTicket(InboundMessage $message, ?Ticketable $user, ?InboundEmail $inboundEmail = null): Ticket
    {
        $body = $this->getSanitizedBody($message);

        if ($user) {
            // Authenticated user — use TicketService so events and activity logging fire
            $ticket = $this->ticketService->create($user, [
                'subject' => $this->sanitizeSubject($message->subject),
                'description' => $body,
                'priority' => config('escalated.default_priority', 'medium'),
                'channel' => 'email',
            ]);

            $inboundEmail?->update(['ticket_id' => $ticket->id]);
            $this->storeInboundAttachments($ticket, $message->attachments);

            return $ticket;
        }

        // Guest ticket — follow the same guest-policy branching as
        // WidgetController::createTicket so the admin settings page
        // affects inbound-created tickets too. See
        // src/Http/Controllers/WidgetController.php:createTicket for
        // the reference implementation.
        $attrs = [
            // Reference property is auto-generated by creating / created hook
            'guest_name' => $message->fromName ?? $this->nameFromEmail($message->fromEmail),
            'guest_email' => $message->fromEmail,
            'subject' => $this->sanitizeSubject($message->subject),
            'description' => $body,
            'status' => TicketStatus::Open,
            'priority' => TicketPriority::from(config('escalated.default_priority', 'medium')),
            'channel' => 'email',
        ];

        $mode = EscalatedSettings::get('guest_policy_mode', 'unassigned');
        // The shared account must not stand in for a sender nobody identified:
        // without a guest address, customer mail would go to that account.
        if ($mode === 'guest_user' && trim($message->fromEmail) !== '') {
            $guestUserId = EscalatedSettings::get('guest_policy_user_id');
            if (! empty($guestUserId)) {
                $attrs['requester_type'] = config('escalated.user_model', 'App\\Models\\User');
                $attrs['requester_id'] = $guestUserId;
            } else {
                // Misconfigured guest_user (zero / missing id): fall
                // through to unassigned.
                $attrs['guest_token'] = Str::random(64);
            }
        } else {
            $attrs['guest_token'] = Str::random(64);
        }

        $ticket = Ticket::create($attrs);
        $inboundEmail?->update(['ticket_id' => $ticket->id]);

        // Handle attachments
        $this->storeInboundAttachments($ticket, $message->attachments);

        // TicketCreated event is automatically dispatched by the Ticket model's $dispatchesEvents property

        return $ticket;
    }

    /**
     * Log the inbound email to the database for audit trail.
     *
     * Returns the record and whether this call claimed it for processing.
     * Message-IDs are unique, so a redelivery (a provider retry, or one
     * that arrives while the first copy is still being processed) finds
     * the existing record and is not processed again, except when
     * {@see reclaim()} takes it back.
     *
     * @return array{0: InboundEmail, 1: bool}
     */
    protected function logInboundEmail(InboundMessage $message, string $adapter): array
    {
        $messageId = filled($message->messageId) ? $message->messageId : null;
        $attributes = [
            'message_id' => $messageId,
            'from_email' => $message->fromEmail,
            'from_name' => $message->fromName,
            'to_email' => $message->toEmail,
            'subject' => $message->subject,
            'body_text' => $message->bodyText,
            'body_html' => $this->sanitizeHtml($message->bodyHtml),
            'raw_headers' => $message->getRawHeadersString(),
            'status' => 'pending',
            'adapter' => $adapter,
        ];

        if ($messageId !== null) {
            $existing = InboundEmail::where('message_id', $messageId)->first();
            if ($existing) {
                return [$existing, $this->reclaim($existing, $attributes)];
            }
        }

        try {
            // Savepoint, so a lost race does not abort a surrounding transaction.
            $inboundEmail = (new InboundEmail)->getConnection()->transaction(
                fn () => InboundEmail::create($attributes),
            );

            return [$inboundEmail, true];
        } catch (UniqueConstraintViolationException $exception) {
            if ($messageId === null) {
                throw $exception;
            }

            // A concurrent delivery of the same Message-ID logged it first.
            return [InboundEmail::where('message_id', $messageId)->firstOrFail(), false];
        }
    }

    /**
     * Claim a record back for another attempt: one that failed, or one
     * left pending for longer than STALE_PENDING_MINUTES (its worker most
     * likely died). A record that already has a ticket is never claimed,
     * so a retry cannot open a second ticket or post a second reply. The
     * conditions are part of the update, so concurrent retries cannot
     * both claim it.
     */
    protected function reclaim(InboundEmail $existing, array $attributes): bool
    {
        $staleBefore = now()->subMinutes(self::STALE_PENDING_MINUTES);

        $claimed = InboundEmail::whereKey($existing->getKey())
            ->whereNull('ticket_id')
            ->where(fn ($query) => $query->where('status', 'failed')->orWhere(
                fn ($query) => $query->where('status', 'pending')->where('updated_at', '<', $staleBefore),
            ))
            ->update([...$attributes, 'error_message' => null, 'processed_at' => null]) === 1;

        if ($claimed) {
            $existing->refresh();
        }

        return $claimed;
    }

    /**
     * Record a message that could not be read or logged, so a poller can count
     * it as handled. Holds only what fits in any database; the message itself
     * stays in the mailbox, where $mailboxId names it.
     */
    public function recordUnreadable(string $adapter, \Throwable $error, ?InboundMessage $message = null, ?string $mailboxId = null): InboundEmail
    {
        $text = fn (?string $value): string => str_replace("\0", '', mb_scrub((string) $value, 'UTF-8'));

        return InboundEmail::create([
            'from_email' => Str::limit($text($message?->fromEmail), 250, ''),
            'to_email' => Str::limit($text($message?->toEmail), 250, ''),
            'subject' => Str::limit($text($message?->subject), 200, ''),
            'status' => 'failed',
            'error_message' => Str::limit(($mailboxId !== null ? $mailboxId.': ' : '').$text($error->getMessage()), 1000),
            'adapter' => $adapter,
            'processed_at' => now(),
        ]);
    }

    /**
     * How long a record may stay pending before a redelivery may take it over.
     */
    protected const STALE_PENDING_MINUTES = 10;

    /**
     * Dangerous file extensions that should never be accepted from inbound emails.
     */
    protected const BLOCKED_EXTENSIONS = [
        'exe', 'bat', 'cmd', 'com', 'msi', 'scr', 'pif', 'vbs', 'vbe',
        'js', 'jse', 'wsf', 'wsh', 'ps1', 'psm1', 'psd1', 'reg',
        'cpl', 'hta', 'inf', 'lnk', 'sct', 'shb', 'sys', 'drv',
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar',
        'sh', 'bash', 'csh', 'ksh', 'pl', 'py', 'rb',
        'dll', 'so', 'dylib',
    ];

    /**
     * Store email attachments from raw content to disk and create Attachment records.
     */
    protected function storeInboundAttachments($attachable, array $attachments): void
    {
        if (empty($attachments)) {
            return;
        }

        $maxSize = config('escalated.tickets.max_attachment_size_kb', 10240) * 1024;
        $maxCount = config('escalated.tickets.max_attachments_per_reply', 5);

        $stored = 0;

        foreach ($attachments as $attachment) {
            if ($stored >= $maxCount) {
                break;
            }

            $content = $attachment['content'] ?? '';
            $size = strlen($content);

            // Skip oversized attachments
            if ($size > $maxSize) {
                Log::info('Escalated: Skipped oversized inbound attachment.', [
                    'filename' => $attachment['filename'] ?? 'unknown',
                    'size' => $size,
                    'max' => $maxSize,
                ]);

                continue;
            }

            $extension = strtolower(pathinfo($attachment['filename'] ?? '', PATHINFO_EXTENSION) ?: 'bin');

            // Block dangerous file extensions
            if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
                Log::info('Escalated: Blocked dangerous inbound attachment.', [
                    'filename' => $attachment['filename'] ?? 'unknown',
                    'extension' => $extension,
                ]);

                continue;
            }

            $this->attachmentService->storeContent(
                $attachable,
                $content,
                $attachment['filename'] ?? 'attachment',
                $attachment['contentType'] ?? 'application/octet-stream',
            );

            $stored++;
        }
    }

    /**
     * Sanitize the email subject for use as a ticket subject.
     * Removes common prefixes like RE:, FW:, etc.
     */
    protected function sanitizeSubject(string $subject): string
    {
        // Remove common reply/forward prefixes (may be stacked: FW: RE: ...)
        $cleaned = (string) preg_replace('/^(?:(?:RE|FWD?)\s*+:\s*+)++/i', '', trim($subject));

        // Remove ticket reference brackets if present (will be re-added)
        $prefix = EscalatedSettings::get('ticket_reference_prefix', 'ESC');
        $cleaned = preg_replace('/\['.preg_quote($prefix, '/').'-\d+\]\s*/', '', $cleaned);

        return trim($cleaned) ?: '(No Subject)';
    }

    /**
     * Sanitize HTML content from inbound emails to prevent XSS.
     * Keeps ordinary formatting only; see {@see HtmlSanitizer}.
     */
    protected function sanitizeHtml(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        return HtmlSanitizer::sanitize($html);
    }

    /**
     * Get sanitized body content from an inbound message.
     * Prefers text body over HTML for safety; sanitizes HTML if used.
     * With $stripQuotes, quoted history is cut first ({@see QuotedReply}).
     */
    protected function getSanitizedBody(InboundMessage $message, bool $stripQuotes = false): string
    {
        // Prefer plain text — no XSS risk
        if (! empty($message->bodyText)) {
            return $stripQuotes ? QuotedReply::stripText($message->bodyText) : $message->bodyText;
        }

        // Fall back to sanitized HTML
        if (! empty($message->bodyHtml)) {
            return $this->sanitizeHtml($stripQuotes ? QuotedReply::stripHtml($message->bodyHtml) : $message->bodyHtml) ?? '';
        }

        return '';
    }

    /**
     * Derive a display name from an email address.
     */
    protected function nameFromEmail(string $email): string
    {
        $local = Str::before($email, '@');

        // Convert common separators to spaces and capitalize
        return Str::title(str_replace(['.', '_', '-', '+'], ' ', $local));
    }
}

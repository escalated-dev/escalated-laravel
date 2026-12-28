<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\TicketChannel;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events\ChatAssigned;
use Escalated\Laravel\Events\ChatEnded;
use Escalated\Laravel\Events\ChatMessage;
use Escalated\Laravel\Events\ChatStarted;
use Escalated\Laravel\Events\ChatTransferred;
use Escalated\Laravel\Events\ChatTyping;
use Escalated\Laravel\Events\TicketUpdated;
use Escalated\Laravel\Exceptions\InvalidAssigneeException;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Scopes\TicketChildVisibilityScope;
use Escalated\Laravel\Models\Scopes\TicketVisibilityScope;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ChatSessionService
{
    public function __construct(
        protected ChatRoutingService $routingService
    ) {}

    /**
     * Start a new chat session. Creates a ticket (status: live, channel: chat) and a chat session (status: waiting).
     */
    public function startChat(array $data): array
    {
        return app(GuestEmailVerification::class)->consume(
            $data['verification_id'] ?? '', $data['verification_code'] ?? '', $data['email'] ?? '', 'chat',
            fn () => $this->startVerifiedChat($data)
        );
    }

    /**
     * Start a chat for a signed-in visitor (WidgetVisitor) without an
     * emailed code. The caller supplies the account's own name and email;
     * with `$requester` the chat's ticket is linked to that account, and the
     * visitor's lines are written as the requester's.
     */
    public function startChatWithoutCode(array $data, ?Model $requester = null): array
    {
        return Escalated::db()->transaction(fn () => $this->startVerifiedChat($data, $requester));
    }

    protected function startVerifiedChat(array $data, ?Model $requester = null): array
    {
        $email = GuestEmailVerification::email($data['email']);
        $contact = Contact::findOrCreateByEmail($email, $data['name']);
        $ticket = new Ticket([
            'subject' => $data['subject'] ?? 'Live Chat',
            'description' => $data['message'] ?? '',
            'status' => TicketStatus::Live,
            'priority' => TicketPriority::from($data['priority'] ?? config('escalated.default_priority', 'medium')),
            'channel' => TicketChannel::Chat,
            'department_id' => $data['department_id'] ?? null,
            'guest_name' => $data['name'] ?? null,
            'guest_email' => $email,
            'guest_verified_email' => $email,
            'guest_email_verified_at' => now(),
            'contact_id' => $contact->id,
            'chat_metadata' => $data['metadata'] ?? null,
        ]);
        $ticket->deferCreatedEvent = true;
        app(GuestTicketService::class)->applyIdentityPolicy($ticket);
        if ($requester !== null) {
            $ticket->requester()->associate($requester);
        }
        $ticket->save();
        $token = app(GuestAccess::class)->issue($ticket, 'chat');

        $session = ChatSession::create([
            'ticket_id' => $ticket->id,
            'customer_session_id' => hash('sha256', $token),
            'status' => ChatSessionStatus::Waiting,
            'started_at' => now(),
            'metadata' => $data['metadata'] ?? null,
        ]);

        // The opening message is also the first line of the transcript. The
        // widget and the agent's chat read replies, so record it as the
        // visitor's first chat reply. It is the ticket's description too, and
        // TicketCreated already announces it, so no ReplyCreated is raised.
        $message = trim((string) ($data['message'] ?? ''));
        if ($message !== '') {
            $opening = new Reply([
                'ticket_id' => $ticket->id,
                'body' => $data['message'],
                'is_internal_note' => false,
                'type' => 'reply',
                'metadata' => ['chat_opening_message' => true],
                // A ticket given a requester (guest_policy_mode = guest_user)
                // records the visitor's lines as the requester's, as message() does.
                'author_type' => $ticket->requester_id !== null ? $ticket->requester_type : null,
                'author_id' => $ticket->requester_id,
            ]);
            $opening->deferCreatedEvent = true;
            $opening->save();
        }

        $ticket->dispatchCreatedAfterCommit();
        $this->afterCommit($ticket, function () use ($session) {
            $session->refresh();
            $this->routingService->evaluateRouting($session);
            ChatStarted::dispatch($session->fresh());
        });

        return [
            'id' => $token,
            'session_id' => $token,
            'expires_at' => $ticket->guest_access_expires_at->toIso8601String(),
            'ticket_reference' => $ticket->reference,
            'status' => $session->status->value,
            'agent_name' => $session->agent?->name,
        ];
    }

    /**
     * Give a waiting chat to the agent who accepts it. False when it is no
     * longer waiting; of two agents accepting together, one gets it.
     *
     * @throws InvalidAssigneeException when the agent is not staff or cannot see the ticket
     */
    public function acceptChat(ChatSession $session, int|string $agentId): bool
    {
        $agent = Escalated::findUser($agentId);

        // The ticket may have moved since the session was loaded, so both are
        // read again and locked.
        $ticket = Escalated::db()->transaction(function () use ($session, $agent, $agentId) {
            [$ticket, $current] = $this->lockChat($session);

            if (! $agent || ! $ticket || ! app(AssignmentService::class)->canTake($agent, $ticket)) {
                throw new InvalidAssigneeException('Only staff who can see the ticket can accept this chat.');
            }
            if ($current?->status !== ChatSessionStatus::Waiting) {
                return null;
            }
            $this->ensureSaved($current->claim($agentId));
            $ticket->fill(['assigned_to' => $agentId]);
            $this->ensureSaved(Ticket::withoutUpdatedEvent(fn () => $ticket->save()));

            return $ticket;
        }, 3);

        $session->refresh();
        if (! $ticket) {
            return false;
        }
        $session->setRelation('ticket', $ticket);

        $this->afterCommit($ticket, function () use ($session, $ticket) {
            if ($ticket->wasChanged()) {
                TicketUpdated::dispatch($ticket);
            }
            ChatAssigned::dispatch($session);
        });

        return true;
    }

    /**
     * The session's ticket and the session as stored now, locked until the
     * transaction ends, always in this order.
     *
     * @return array{0: ?Ticket, 1: ?ChatSession}
     */
    protected function lockChat(ChatSession $session): array
    {
        return [
            $this->currentTicket($session, lock: true),
            ChatSession::withoutGlobalScope(TicketChildVisibilityScope::class)->lockForUpdate()->find($session->getKey()),
        ];
    }

    /** The session's ticket as stored now, whether or not the signed-in user may see it. */
    protected function currentTicket(ChatSession $session, bool $lock = false): ?Ticket
    {
        return Ticket::withoutGlobalScope(TicketVisibilityScope::class)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->find($session->ticket_id);
    }

    /** A save returns false when a model observer refuses it. Throwing rolls the transaction back. */
    protected function ensureSaved(bool $saved): void
    {
        if (! $saved) {
            throw ValidationException::withMessages(['session' => 'The chat could not be saved.']);
        }
    }

    /**
     * Assign an agent to a chat session.
     */
    public function assignAgent(ChatSession $session, int|string $agentId): void
    {
        $session->update([
            'agent_id' => $agentId,
            'status' => ChatSessionStatus::Active,
        ]);

        $session->ticket->update(['assigned_to' => $agentId]);

        $session->refresh();

        ChatAssigned::dispatch($session);
    }

    /**
     * End a chat session and close the ticket.
     */
    public function endChat(ChatSession $session, string $endedBy = 'system'): void
    {
        $session->update([
            'status' => ChatSessionStatus::Ended,
            'ended_at' => now(),
        ]);

        $ticket = $session->ticket;
        $ticket->update([
            'status' => TicketStatus::Closed,
            'closed_at' => now(),
            'chat_ended_at' => now(),
        ]);

        ChatEnded::dispatch($session, $endedBy);
    }

    /**
     * Transfer a chat to another agent or department. An agent must be able
     * to take the ticket in the department it ends up in.
     *
     * @throws InvalidAssigneeException when the agent may not take the chat
     */
    public function transferChat(ChatSession $session, int|string|null $toAgentId = null, int|string|null $toDepartmentId = null): void
    {
        $ticketUpdates = $toDepartmentId ? ['department_id' => $toDepartmentId] : [];
        $sessionUpdates = [];

        if ($toAgentId) {
            $ticketUpdates['assigned_to'] = $toAgentId;
            $sessionUpdates['agent_id'] = $toAgentId;
        } elseif ($toDepartmentId) {
            $ticketUpdates['assigned_to'] = null;
            $sessionUpdates = ['agent_id' => null, 'status' => ChatSessionStatus::Waiting];
        }

        // Saved together, and announced only once both are.
        [$ticket, $ticketChanged, $fromAgentId] = Escalated::db()->transaction(function () use ($session, $ticketUpdates, $sessionUpdates, $toAgentId, $toDepartmentId) {
            [$ticket, $current] = $this->lockChat($session);
            $this->ensureSaved($ticket && $current);
            $fromAgentId = $current->agent_id;

            if ($toAgentId) {
                app(AssignmentService::class)->ensureAssignable($ticket, $toAgentId, $toDepartmentId);
            }

            $ticket->fill($ticketUpdates);
            $ticketChanged = $ticket->isDirty();
            $this->ensureSaved(Ticket::withoutUpdatedEvent(fn () => $ticket->save()));
            $this->ensureSaved($current->update($sessionUpdates));

            return [$ticket, $ticketChanged, $fromAgentId];
        }, 3);

        $session->refresh();
        $session->setRelation('ticket', $ticket);

        $this->afterCommit($ticket, function () use ($session, $ticket, $ticketChanged, $fromAgentId, $toAgentId, $toDepartmentId) {
            $session->refresh();
            // The signed-in agent may not see the ticket in its new department,
            // and the same transaction may have moved it on since.
            $current = $this->currentTicket($session);
            $ticket = $current ?? $ticket;
            $session->setRelation('ticket', $ticket);

            ChatTransferred::dispatch($session, $fromAgentId, $toAgentId, $toDepartmentId);

            if (! $toAgentId && $toDepartmentId && $current
                && $session->status === ChatSessionStatus::Waiting
                && (string) $current->department_id === (string) $toDepartmentId) {
                $ticketChanged = $this->routingService->route($session) || $ticketChanged;
            }

            // After routing, so the ticket is announced once, with its agent.
            if ($ticketChanged) {
                TicketUpdated::dispatch($ticket);
            }
        });
    }

    /** Run the callback once the transaction commits (at once outside one), in the ticket's tenant. */
    protected function afterCommit(Ticket $ticket, callable $callback): void
    {
        $tenant = app(TenantContext::class)->enabled() ? (string) $ticket->tenant_id : null;

        Escalated::db()->afterCommit(fn () => $tenant !== null
            ? app(TenantContext::class)->run($tenant, $callback)
            : $callback());
    }

    /**
     * Send a message in a chat session (creates a reply on the ticket).
     *
     * $author is the user id of the staff member sending it, or the author
     * model itself (the ticket's requester, for a visitor's message on a
     * ticket that has one). Null leaves the reply without an author.
     */
    public function sendMessage(ChatSession $session, string $body, int|string|Model|null $author, bool $isAgent): Reply
    {
        $replyData = [
            'ticket_id' => $session->ticket_id,
            'body' => $body,
            'is_internal_note' => false,
            'type' => 'reply',
        ];

        if ($author !== null && $author !== '' && ! $author instanceof Model) {
            $author = Escalated::findUser($author);
        }

        if ($author instanceof Model) {
            $replyData['author_type'] = $author->getMorphClass();
            $replyData['author_id'] = $author->getKey();
        }

        $reply = Reply::create($replyData);

        ChatMessage::dispatch($session, $reply, $isAgent);

        return $reply;
    }

    /**
     * Update the typing indicator for a chat session. $userName names the
     * staff member typing; without it the session's agent is named.
     */
    public function updateTyping(ChatSession $session, bool $isAgent, ?string $userName = null): void
    {
        $column = $isAgent ? 'agent_typing_at' : 'customer_typing_at';
        $session->update([$column => now()]);

        if (! $isAgent) {
            $userName = null;
        } elseif ($userName === null && $session->agent_id) {
            $userName = $session->agent?->name;
        }

        ChatTyping::dispatch($session, $isAgent, $userName);
    }

    /**
     * Rate a completed chat session.
     */
    public function rateChat(ChatSession $session, int $rating, ?string $comment = null): void
    {
        $session->update([
            'rating' => $rating,
            'rating_comment' => $comment,
        ]);
    }
}

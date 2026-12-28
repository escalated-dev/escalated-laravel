<?php

namespace Escalated\Laravel\Drivers;

use Escalated\Laravel\Contracts\CreatesAgentTickets;
use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Contracts\TicketDriver;
use Escalated\Laravel\Enums\ActivityType;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AgentTicketCreator;
use Escalated\Laravel\Services\AttachmentService;
use Escalated\Laravel\Services\MentionService;
use Escalated\Laravel\Support\TicketListFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

class LocalDriver implements CreatesAgentTickets, TicketDriver
{
    /** The most tickets listTickets() returns on a page. */
    protected const MAX_PER_PAGE = 100;

    protected const ALLOWED_SORT_COLUMNS = [
        'created_at', 'updated_at', 'status', 'priority',
        'subject', 'reference', 'assigned_to', 'department_id',
        'resolved_at', 'closed_at',
    ];

    public function __construct(
        protected AttachmentService $attachmentService,
        protected MentionService $mentionService,
    ) {}

    public function createTicket(Ticketable $requester, array $data): Ticket
    {
        $ticket = Ticket::create([
            'requester_type' => $requester->getMorphClass(),
            'requester_id' => $requester->getKey(),
            'subject' => $data['subject'],
            'description' => $data['description'],
            'status' => TicketStatus::Open,
            'priority' => TicketPriority::tryFrom($data['priority'] ?? '') ?? TicketPriority::from(config('escalated.default_priority', 'medium')),
            'ticket_type' => in_array($data['ticket_type'] ?? '', Ticket::TYPES, true) ? $data['ticket_type'] : 'question',
            'channel' => $data['channel'] ?? 'web',
            'department_id' => $data['department_id'] ?? null,
            'metadata' => $data['metadata'] ?? null,
        ]);

        if (! empty($data['attachments'])) {
            $this->attachmentService->storeMany($ticket, $data['attachments']);
        }

        if (! empty($data['tags'])) {
            $ticket->tags()->sync($data['tags']);
        }

        $this->logActivity($ticket, ActivityType::StatusChanged, $requester, [
            'new_status' => TicketStatus::Open->value,
        ]);

        // TicketCreated event is automatically dispatched by the Ticket model's $dispatchesEvents property

        return $ticket->fresh();
    }

    public function createAgentTicket(Model&Ticketable $actor, array $data): Ticket
    {
        return app(AgentTicketCreator::class)->create($actor, $data);
    }

    public function updateTicket(Ticket $ticket, array $data): Ticket
    {
        $updateData = collect($data)->only(['subject', 'description', 'metadata', 'ticket_type'])->toArray();

        if (isset($updateData['ticket_type']) && ! in_array($updateData['ticket_type'], Ticket::TYPES, true)) {
            unset($updateData['ticket_type']);
        }

        $ticket->update($updateData);

        // TicketUpdated event is automatically dispatched by the Ticket model's $dispatchesEvents property

        return $ticket->fresh();
    }

    public function transitionStatus(Ticket $ticket, TicketStatus $newStatus, ?Ticketable $causer = null): Ticket
    {
        return $ticket->transitionTo($newStatus, $causer);
    }

    public function assignTicket(Ticket $ticket, int|string $agentId, ?Ticketable $causer = null): Ticket
    {
        return $ticket->assign($agentId, $causer);
    }

    public function unassignTicket(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $ticket->unassignTicket($causer);
    }

    public function addReply(Ticket $ticket, Ticketable $author, string $body, bool $isNote = false, array $attachments = []): Reply
    {
        $reply = $ticket->addReply($author, $body, $isNote);

        if (! empty($attachments)) {
            $this->attachmentService->storeMany($reply, $attachments);
        }

        // Process @mentions in the reply body; only staff can mention anyone.
        if ($this->mentionService->authoredByStaff($reply)) {
            $mentionedUserIds = $this->mentionService->extractMentions($body);
            $this->mentionService->processMentions($reply, $mentionedUserIds);
        }

        return $reply->fresh();
    }

    public function getTicket(int|string $id): Ticket
    {
        // A reference is the prefix in force when the ticket was made, a
        // dash and the zero-padded id (Ticket::generateReference()), so any
        // value that is not a plain id is looked up as a reference.
        if (is_string($id) && ! ctype_digit($id)) {
            return Ticket::where('reference', $id)->firstOrFail();
        }

        return Ticket::findOrFail($id);
    }

    public function listTickets(array $filters = [], ?Ticketable $for = null): LengthAwarePaginator
    {
        $query = Ticket::query()->with(['requester', 'assignee', 'department', 'tags', 'latestReply.author']);

        TicketListFilters::apply($query, $filters, $for);

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortDir = strtolower($filters['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        if (! in_array($sortBy, self::ALLOWED_SORT_COLUMNS, true)) {
            $sortBy = 'created_at';
        }

        $query->orderBy($sortBy, $sortDir);

        // Tickets created in the same second share a sort value; the id keeps
        // pages from repeating or dropping rows.
        if ($sortBy !== 'id') {
            $query->orderBy('id', $sortDir);
        }

        $perPage = (int) ($filters['per_page'] ?? 0);

        return $query->paginate($perPage > 0 ? min($perPage, self::MAX_PER_PAGE) : 15);
    }

    public function addTags(Ticket $ticket, array $tagIds, ?Ticketable $causer = null): Ticket
    {
        $ticket->tags()->syncWithoutDetaching($tagIds);

        foreach ($tagIds as $tagId) {
            $this->logActivity($ticket, ActivityType::TagAdded, $causer, ['tag_id' => $tagId]);

            $tag = Tag::find($tagId);
            if ($tag) {
                Events\TagAddedToTicket::dispatch($ticket, $tag);
            }
        }

        return $ticket->fresh();
    }

    public function removeTags(Ticket $ticket, array $tagIds, ?Ticketable $causer = null): Ticket
    {
        $ticket->tags()->detach($tagIds);

        foreach ($tagIds as $tagId) {
            $this->logActivity($ticket, ActivityType::TagRemoved, $causer, ['tag_id' => $tagId]);

            $tag = Tag::find($tagId);
            if ($tag) {
                Events\TagRemovedFromTicket::dispatch($ticket, $tag);
            }
        }

        return $ticket->fresh();
    }

    public function changeDepartment(Ticket $ticket, int $departmentId, ?Ticketable $causer = null): Ticket
    {
        return $ticket->changeDepartment($departmentId, $causer);
    }

    public function changePriority(Ticket $ticket, TicketPriority $priority, ?Ticketable $causer = null): Ticket
    {
        return $ticket->changePriority($priority, $causer);
    }

    protected function logActivity(Ticket $ticket, ActivityType $type, ?Ticketable $causer = null, array $properties = []): void
    {
        $ticket->logActivity($type, $causer, $properties);
    }
}

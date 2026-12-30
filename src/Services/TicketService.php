<?php

namespace Escalated\Laravel\Services;

use Carbon\Carbon;
use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Enums\ActivityType;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\EscalatedManager;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class TicketService
{
    public function __construct(protected EscalatedManager $manager) {}

    public function create(Ticketable $requester, array $data): Ticket
    {
        return $this->manager->driver()->createTicket($requester, $data);
    }

    /**
     * Open a ticket for a system caller (an SDK or native plugin) whose
     * requester is a contact or nobody, never a user it names. The same
     * bookkeeping as create(): the default priority and type, the
     * TicketCreated event (SLA, workflows, webhooks, plugins) and the opening
     * activity by $causer; a status other than open is reached through
     * changeStatus(), so it is announced and logged like any status change.
     *
     * @param  array<string, mixed>  $attributes  subject, description, priority, status, ticket_type, channel, department_id, metadata, contact_id
     */
    public function createForSystem(array $attributes, ?Ticketable $causer = null): Ticket
    {
        $status = $attributes['status'] ?? TicketStatus::Open;
        $status = $status instanceof TicketStatus ? $status : TicketStatus::from($status);
        if ($status !== TicketStatus::Open && ! TicketStatus::Open->canTransitionTo($status)) {
            throw new \InvalidArgumentException("A new ticket cannot be {$status->value}");
        }

        $priority = $attributes['priority'] ?? null;
        $ticket = Ticket::create([
            'subject' => $attributes['subject'],
            'description' => $attributes['description'] ?? '',
            'status' => TicketStatus::Open,
            'priority' => $priority instanceof TicketPriority ? $priority
                : (TicketPriority::tryFrom((string) $priority) ?? TicketPriority::from(config('escalated.default_priority', 'medium'))),
            'ticket_type' => in_array($attributes['ticket_type'] ?? '', Ticket::TYPES, true) ? $attributes['ticket_type'] : 'question',
            'channel' => $attributes['channel'] ?? 'api',
            'department_id' => $attributes['department_id'] ?? null,
            'contact_id' => $attributes['contact_id'] ?? null,
            'metadata' => $attributes['metadata'] ?? null,
        ]);

        $ticket->logActivity(ActivityType::StatusChanged, $causer, [
            'new_status' => TicketStatus::Open->value,
        ]);

        if ($status !== TicketStatus::Open) {
            $ticket = $this->changeStatus($ticket->fresh(), $status, $causer);
        }

        return $ticket->fresh();
    }

    public function update(Ticket $ticket, array $data): Ticket
    {
        return $this->manager->driver()->updateTicket($ticket, $data);
    }

    public function changeStatus(Ticket $ticket, TicketStatus $status, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->transitionStatus($ticket, $status, $causer);
    }

    public function reply(Ticket $ticket, Ticketable $author, string $body, array $attachments = []): Reply
    {
        return $this->manager->driver()->addReply($ticket, $author, $body, false, $attachments);
    }

    public function addNote(Ticket $ticket, Ticketable $author, string $body, array $attachments = []): Reply
    {
        return $this->manager->driver()->addReply($ticket, $author, $body, true, $attachments);
    }

    public function find(int|string $id): Ticket
    {
        return $this->manager->driver()->getTicket($id);
    }

    public function list(array $filters = [], ?Ticketable $for = null): LengthAwarePaginator
    {
        return $this->manager->driver()->listTickets($filters, $for);
    }

    public function changePriority(Ticket $ticket, TicketPriority $priority, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->changePriority($ticket, $priority, $causer);
    }

    public function addTags(Ticket $ticket, array $tagIds, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->addTags($ticket, $tagIds, $causer);
    }

    public function removeTags(Ticket $ticket, array $tagIds, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->removeTags($ticket, $tagIds, $causer);
    }

    public function changeDepartment(Ticket $ticket, int $departmentId, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->changeDepartment($ticket, $departmentId, $causer);
    }

    public function close(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Closed, $causer);
    }

    public function resolve(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Resolved, $causer);
    }

    public function reopen(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Reopened, $causer);
    }

    /**
     * Reopen a resolved or closed ticket after its requester replies, the
     * rule an inbound email reply follows, so escalated:close-resolved does
     * not close a ticket the customer is still writing on. A transition the
     * configured workflow does not allow leaves the status as it is.
     */
    public function reopenAfterRequesterReply(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        if (! in_array($ticket->status, [TicketStatus::Resolved, TicketStatus::Closed], true)) {
            return $ticket;
        }

        try {
            return $this->reopen($ticket, $causer);
        } catch (\InvalidArgumentException) {
            return $ticket;
        }
    }

    public function snoozeTicket(Ticket $ticket, Carbon $until, Ticketable $by): Ticket
    {
        $ticket->update([
            'snoozed_until' => $until,
            'snoozed_by' => $by->getKey(),
            'status_before_snooze' => $ticket->status->value,
        ]);

        $ticket->logActivity(ActivityType::Snoozed, $by, [
            'snoozed_until' => $until->toIso8601String(),
        ]);

        return $ticket->fresh();
    }

    /**
     * Snoozing leaves the status alone, so waking does too: a status set
     * while the ticket was snoozed stays.
     */
    public function unsnoozeTicket(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        $ticket->update([
            'snoozed_until' => null,
            'snoozed_by' => null,
            'status_before_snooze' => null,
        ]);

        $ticket->logActivity(ActivityType::Unsnoozed, $causer);

        return $ticket->fresh();
    }

    /**
     * Split a reply from the source ticket into a new ticket.
     */
    public function splitTicket(Ticket $source, Reply $reply, array $data = []): Ticket
    {
        app(TenantContext::class)->assertOwns($source);
        app(TenantContext::class)->assertOwns($reply);
        abort_unless((string) $reply->ticket_id === (string) $source->getKey(), 403);
        // The text becomes the new ticket's description, which the customer reads.
        abort_if($reply->is_internal_note, 422, 'An internal note cannot be split into a ticket.');

        return Escalated::db()->transaction(function () use ($source, $reply, $data) {
            $subject = $data['subject'] ?? 'Split from '.$source->reference.': '.$source->subject;

            $newTicket = Ticket::create([
                'subject' => $subject,
                'description' => $reply->body,
                'status' => TicketStatus::Open,
                'priority' => $source->priority,
                'requester_type' => $source->requester_type,
                'requester_id' => $source->requester_id,
                'department_id' => $source->department_id,
                'guest_name' => $source->guest_name,
                'guest_email' => $source->guest_email,
            ]);

            $tagIds = $source->tags()->pluck('id')->all();
            if ($tagIds) {
                $newTicket->tags()->sync($tagIds);
            }

            TicketLink::create([
                'parent_ticket_id' => $source->id,
                'child_ticket_id' => $newTicket->id,
                'link_type' => 'split',
            ]);

            Reply::create([
                'ticket_id' => $source->id,
                'body' => "Split to #{$newTicket->reference}",
                'is_internal_note' => true,
                'is_pinned' => false,
                'author_type' => null,
                'author_id' => null,
                'metadata' => [
                    'system_note' => true,
                    'split_to' => $newTicket->reference,
                ],
            ]);

            $source->logActivity(ActivityType::TicketSplit, null, [
                'split_to' => $newTicket->reference,
                'split_to_id' => $newTicket->id,
            ]);

            Reply::create([
                'ticket_id' => $newTicket->id,
                'body' => "Split from #{$source->reference}",
                'is_internal_note' => true,
                'is_pinned' => false,
                'author_type' => null,
                'author_id' => null,
                'metadata' => [
                    'system_note' => true,
                    'split_from' => $source->reference,
                ],
            ]);

            $newTicket->logActivity(ActivityType::TicketSplit, null, [
                'split_from' => $source->reference,
                'split_from_id' => $source->id,
            ]);

            return $newTicket->fresh();
        });
    }
}

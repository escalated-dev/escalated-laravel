<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Mcp\ToolException;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Support\RoutePermissions;
use Illuminate\Validation\Rule;

/**
 * Status, priority and "assign to me", through the same services as the agent
 * UI. Off when the admin turns off mcp_allow_ticket_updates.
 */
class UpdateTicket extends McpTool
{
    public function __construct(
        protected TicketService $tickets,
        protected AssignmentService $assignments,
    ) {}

    public function name(): string
    {
        return 'update_ticket';
    }

    public function title(): string
    {
        return 'Update a ticket';
    }

    public function description(): string
    {
        return 'Change a ticket\'s status or priority, or assign it to yourself. Give at least one of status, priority or assign_to_me.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'status' => [
                'type' => 'string',
                'enum' => $this->statuses(),
                'description' => 'The new status.',
            ],
            'priority' => [
                'type' => 'string',
                'enum' => array_column(TicketPriority::cases(), 'value'),
                'description' => 'The new priority.',
            ],
            'assign_to_me' => ['type' => 'boolean', 'description' => 'true assigns the ticket to you.'],
        ];
    }

    protected function required(): array
    {
        return ['reference'];
    }

    public function rules(): array
    {
        return [
            'reference' => ['required', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::in($this->statuses())],
            'priority' => ['sometimes', 'string', Rule::in(array_column(TicketPriority::cases(), 'value'))],
            'assign_to_me' => ['sometimes', 'boolean'],
        ];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    public function enabled(): bool
    {
        return McpSettings::allowTicketUpdates();
    }

    public function disabledMessage(): string
    {
        return 'Changing tickets from an AI assistant is turned off by your Escalated admin. Use add_internal_note to suggest the change, and a person can make it from the ticket page.';
    }

    public function permissionsFor(array $arguments): array
    {
        $required = [];
        if (isset($arguments['status']) || isset($arguments['priority'])) {
            $required[] = 'ticket.edit';
        }
        if (isset($arguments['status']) && in_array($arguments['status'], RoutePermissions::CLOSING_STATUSES, true)) {
            $required[] = 'ticket.close';
        }
        if (! empty($arguments['assign_to_me'])) {
            $required[] = 'ticket.assign';
        }

        return $required;
    }

    /** Listed to an agent who may change tickets or take them. */
    public function visibleWith(array $granted): bool
    {
        return in_array('ticket.edit', $granted, true) || in_array('ticket.assign', $granted, true);
    }

    public function handle(array $arguments, mixed $user): array
    {
        $status = isset($arguments['status']) ? TicketStatus::from($arguments['status']) : null;
        $priority = isset($arguments['priority']) ? TicketPriority::from($arguments['priority']) : null;
        $assign = ! empty($arguments['assign_to_me']);

        if (! $status && ! $priority && ! $assign) {
            throw new ToolException('Nothing to change: give status, priority or assign_to_me.');
        }

        $ticket = $this->findTicket($arguments['reference'], $user);
        if ($status || $priority) {
            $this->authorize('update', $ticket, $user, "You may not change ticket {$ticket->reference}.");
        }
        if ($status && $ticket->status !== $status && in_array($status->value, RoutePermissions::CLOSING_STATUSES, true)) {
            $this->authorize('close', $ticket, $user, "You may not close or reopen ticket {$ticket->reference}.");
        }
        if ($assign) {
            $this->authorize('assign', $ticket, $user, "You may not assign ticket {$ticket->reference}.");
        }

        // Checked up front, as the staff API does, so nothing changes when
        // the status move is refused.
        if ($status && $ticket->status !== $status && ! $ticket->status->canTransitionTo($status)) {
            throw new ToolException("Cannot change the status of {$ticket->reference} from {$ticket->status->value} to {$status->value}.");
        }

        $changes = [];

        if ($status && $ticket->status !== $status) {
            $ticket = $this->tickets->changeStatus($ticket, $status, $user);
            $changes[] = "status set to {$status->value}";
        }

        if ($priority && $ticket->priority !== $priority) {
            $ticket = $this->tickets->changePriority($ticket, $priority, $user);
            $changes[] = "priority set to {$priority->value}";
        }

        if ($assign && (string) $ticket->assigned_to !== (string) $user->getKey()) {
            $ticket = $this->assignments->assign($ticket, $user->getKey(), $user);
            $changes[] = 'assigned to you';
        }

        $ticket = $ticket->fresh(['department', 'assignee', 'tags', 'requester']) ?? $ticket;

        return [
            'ticket' => TicketPresenter::summary($ticket),
            'changes' => $changes,
            'message' => $changes === []
                ? "{$ticket->reference} already had those values; nothing changed."
                : "{$ticket->reference}: ".implode(', ', $changes).'.',
        ];
    }

    /** @return list<string> */
    protected function statuses(): array
    {
        return array_values(array_diff(array_column(TicketStatus::cases(), 'value'), [TicketStatus::Live->value]));
    }
}

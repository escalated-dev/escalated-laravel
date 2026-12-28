<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Exceptions\InvalidAssigneeException;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\AccessFeatures;
use Escalated\Laravel\Support\RoutePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class MacroService
{
    public function __construct(
        protected TicketService $ticketService,
        protected AssignmentService $assignmentService,
    ) {}

    /**
     * Apply a macro for the user. Every action is checked first, so a macro
     * with one they may not take, or an assignee who cannot take the ticket,
     * changes nothing.
     *
     * The actions are not one transaction: they send notifications, webhooks
     * and broadcasts as they run, which a rollback could not take back.
     *
     * @throws AuthorizationException
     * @throws InvalidAssigneeException
     */
    public function apply(Macro $macro, Ticket $ticket, Ticketable $causer): Ticket
    {
        $this->authorize($macro, $ticket, $causer);

        foreach ($this->ordered($macro->actions) as $action) {
            $type = $action['type'] ?? null;
            $value = $action['value'] ?? null;

            match ($type) {
                'status' => $this->ticketService->changeStatus($ticket, TicketStatus::from($value), $causer),
                'priority' => $this->ticketService->changePriority($ticket, TicketPriority::from($value), $causer),
                'assign' => $this->assignmentService->assign($ticket, $value, $causer),
                'tags' => $this->ticketService->addTags($ticket, (array) $value, $causer),
                'department' => $this->ticketService->changeDepartment($ticket, (int) $value, $causer),
                'reply' => $this->ticketService->reply($ticket, $causer, $value),
                'note' => $this->ticketService->addNote($ticket, $causer, $value),
                default => null,
            };

            $ticket->refresh();
        }

        return $ticket;
    }

    /**
     * The checks each action gets on its own route: the ticket policy and,
     * while roles & permissions is on, the user's permissions.
     *
     * The user is checked against the ticket as it is now. A macro is one
     * operation on a ticket they may change, so moving it to a department they
     * cannot see does not refuse the actions after the move. An assignee is
     * checked against the ticket as the actions before the assignment leave it.
     */
    protected function authorize(Macro $macro, Ticket $ticket, Ticketable $causer): void
    {
        $gate = Gate::forUser($causer);
        $granted = AccessFeatures::rolesPermissions() ? CheckPermission::userPermissions($causer->getKey()) : null;
        $status = $ticket->status;

        foreach ($macro->actions as $action) {
            $type = (string) ($action['type'] ?? '');
            $value = $action['value'] ?? null;

            foreach ($granted === null ? [] : RoutePermissions::forMacroAction($type, $value) as $slug) {
                if (! in_array($slug, $granted, true)) {
                    throw new AuthorizationException('You do not have the required permission: '.$slug);
                }
            }

            match ($type) {
                'status', 'priority', 'tags', 'department' => $gate->authorize('update', $ticket),
                'assign' => $gate->authorize('assign', $ticket),
                'reply' => $gate->authorize('reply', $ticket),
                'note' => $gate->authorize('addNote', $ticket),
                default => null,
            };

            if ($type === 'status') {
                $next = TicketStatus::from($value);
                if ($next !== $status && in_array($next->value, RoutePermissions::CLOSING_STATUSES, true)) {
                    $gate->authorize('close', $ticket);
                }
                $status = $next;
            }
        }

        $projected = clone $ticket;
        foreach ($this->ordered($macro->actions) as $action) {
            $value = $action['value'] ?? null;

            match ($action['type'] ?? null) {
                'status' => $projected->status = TicketStatus::from($value),
                'priority' => $projected->priority = TicketPriority::from($value),
                'department' => $projected->unsetRelation('department')->department_id = (int) $value,
                'assign' => $this->assignmentService->ensureAssignableByDriver($projected, $value),
                default => null,
            };
        }
    }

    /**
     * The actions in the order they run: as written, except that an assignment
     * waits for the last department change, so nobody is assigned the ticket
     * in a department they were not checked against.
     */
    protected function ordered(array $actions): array
    {
        $actions = array_values($actions);
        $types = array_map(fn ($action) => $action['type'] ?? null, $actions);
        $moved = array_keys($types, 'department', true);
        $end = $moved === [] ? 0 : end($moved) + 1;
        [$assignments, $others] = collect(array_slice($actions, 0, $end))
            ->partition(fn ($action) => ($action['type'] ?? null) === 'assign');

        return [...$others->values(), ...$assignments->values(), ...array_slice($actions, $end)];
    }
}

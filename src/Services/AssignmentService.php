<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\EscalatedManager;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\StaffDirectory;
use Escalated\Laravel\Support\TicketVisibility;
use Illuminate\Database\Eloquent\Collection;

class AssignmentService
{
    public function __construct(
        protected EscalatedManager $manager,
        protected ?SkillRoutingService $skillRoutingService = null,
    ) {}

    public function assign(Ticket $ticket, int|string $agentId, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->assignTicket($ticket, $agentId, $causer);
    }

    public function unassign(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->unassignTicket($ticket, $causer);
    }

    public function reassign(Ticket $ticket, int|string $agentId, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->assignTicket($ticket, $agentId, $causer);
    }

    public function autoAssign(Ticket $ticket): ?Ticket
    {
        $skillRouting = $this->skillRoutingService ??= app(SkillRoutingService::class);
        $matchedAgent = $skillRouting->findMatchingAgents($ticket)
            ->first(fn ($agent) => TicketVisibility::agentCanAccess($agent->getKey(), $ticket));
        if ($matchedAgent) {
            return $this->assign($ticket, $matchedAgent->getKey());
        }

        $agents = $this->departmentAgents($ticket);
        if ($agents->isEmpty()) {
            return null;
        }

        $agentId = $agents->sortBy(function ($agent) {
            return Ticket::where('assigned_to', $agent->getKey())->open()->count();
        })->first()->getKey();

        return $this->assign($ticket, $agentId);
    }

    /**
     * The agents of the ticket's department who can see the ticket: who
     * automatic assignment may pick. None when the ticket has no department.
     */
    public function departmentAgents(Ticket $ticket): Collection
    {
        $department = $ticket->department_id ? Department::find($ticket->department_id) : null;

        if (! $department) {
            return new Collection;
        }

        return $department->agents
            ->filter(fn ($agent) => TicketVisibility::agentCanAccess($agent->getKey(), $ticket))
            ->values();
    }

    /**
     * Who an assignment strategy picks from: the department's agents who can
     * see the ticket or, for a ticket with no department, the staff who can
     * see it. Staff come from StaffDirectory, as for the assignee pickers:
     * the host's agent_scope, or the staff gates over a bounded user query.
     */
    public function candidates(Ticket $ticket): Collection
    {
        if ($ticket->department_id) {
            return $this->departmentAgents($ticket);
        }

        $staff = StaffDirectory::staff(Escalated::userQuery()->orderBy(Escalated::newUserModel()->getKeyName()))
            ->filter(fn ($agent) => TicketVisibility::agentCanAccess($agent->getKey(), $ticket));

        return new Collection($staff->values()->all());
    }

    public function getAgentWorkload(int|string $agentId): array
    {
        return [
            'open' => Ticket::assignedTo($agentId)->open()->count(),
            'resolved_today' => Ticket::assignedTo($agentId)
                ->where('resolved_at', '>=', now()->startOfDay())
                ->count(),
            'sla_breached' => Ticket::assignedTo($agentId)->open()->breachedSla()->count(),
        ];
    }
}

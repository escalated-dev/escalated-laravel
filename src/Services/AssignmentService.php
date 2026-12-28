<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Drivers\CloudDriver;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\EscalatedManager;
use Escalated\Laravel\Exceptions\InvalidAssigneeException;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Scopes\TicketVisibilityScope;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\AssignableAgents;
use Escalated\Laravel\Support\StaffDirectory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class AssignmentService
{
    public function __construct(
        protected EscalatedManager $manager,
        protected ?SkillRoutingService $skillRoutingService = null,
    ) {}

    /** @throws InvalidAssigneeException when the user may not be assigned the ticket */
    public function assign(Ticket $ticket, int|string $agentId, ?Ticketable $causer = null): Ticket
    {
        $this->ensureAssignableByDriver($ticket, $agentId);

        return $this->manager->driver()->assignTicket($ticket, $agentId, $causer);
    }

    /**
     * The check assign() makes, for a caller that needs it beforehand. A
     * hosted ticket's agent is an account on the hosted service, which checks
     * it: the local users table does not list it.
     *
     * @throws InvalidAssigneeException
     */
    public function ensureAssignableByDriver(Ticket $ticket, int|string $agentId, int|string|null $departmentId = null): void
    {
        if (! $this->manager->driver() instanceof CloudDriver) {
            $this->ensureAssignable($ticket, $agentId, $departmentId);
        }
    }

    public function unassign(Ticket $ticket, ?Ticketable $causer = null): Ticket
    {
        return $this->manager->driver()->unassignTicket($ticket, $causer);
    }

    /** @throws InvalidAssigneeException when the user may not be assigned the ticket */
    public function reassign(Ticket $ticket, int|string $agentId, ?Ticketable $causer = null): Ticket
    {
        return $this->assign($ticket, $agentId, $causer);
    }

    /**
     * Tickets go only to staff who can see them, the people the assignee
     * pickers offer (AssignableAgents). For a ticket about to move, pass the
     * department it moves to.
     *
     * @throws InvalidAssigneeException
     */
    public function ensureAssignable(Ticket $ticket, int|string $agentId, int|string|null $departmentId = null): void
    {
        if ($departmentId) {
            $ticket = (clone $ticket)->unsetRelation('department')->setAttribute('department_id', $departmentId);
        }

        $user = Escalated::findUser($agentId);

        if (! $user) {
            throw new InvalidAssigneeException("No user found with ID {$agentId}");
        }
        if (! $this->canTake($user, $ticket)) {
            throw new InvalidAssigneeException('That user cannot be assigned this ticket.');
        }
    }

    /** Whether the user is staff who can see the ticket. */
    public function canTake(Model $agent, Ticket $ticket): bool
    {
        return StaffDirectory::includes($agent) && AssignableAgents::canView($agent, $ticket);
    }

    public function autoAssign(Ticket $ticket): ?Ticket
    {
        $skillRouting = $this->skillRoutingService ??= app(SkillRoutingService::class);
        $matchedAgent = $skillRouting->findMatchingAgents($ticket)
            ->first(fn ($agent) => $this->canTake($agent, $ticket));
        if ($matchedAgent) {
            return $this->assign($ticket, $matchedAgent->getKey());
        }

        // Least busy first, checking each only until one can take the ticket.
        // Their load counts tickets the signed-in agent may not see.
        $agents = $this->departmentMembers($ticket);
        $openTickets = Ticket::query()->withoutGlobalScope(TicketVisibilityScope::class)->open()
            ->whereIn('assigned_to', $agents->modelKeys())
            ->selectRaw('assigned_to, COUNT(*) as aggregate')
            ->groupBy('assigned_to')
            ->pluck('aggregate', 'assigned_to');
        $agent = $agents->sortBy(fn ($agent) => (int) ($openTickets[$agent->getKey()] ?? 0))
            ->first(fn ($agent) => $this->canTake($agent, $ticket));

        return $agent ? $this->assign($ticket, $agent->getKey()) : null;
    }

    /**
     * The agents of the ticket's department who are staff and can see the
     * ticket: who automatic assignment may pick. None when the ticket has no department.
     */
    public function departmentAgents(Ticket $ticket): Collection
    {
        return $this->departmentMembers($ticket)
            ->filter(fn ($agent) => $this->canTake($agent, $ticket))
            ->values();
    }

    protected function departmentMembers(Ticket $ticket): Collection
    {
        $department = $ticket->department_id ? Department::find($ticket->department_id) : null;

        return $department ? $department->agents : new Collection;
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
            ->filter(fn ($agent) => AssignableAgents::canView($agent, $ticket));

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

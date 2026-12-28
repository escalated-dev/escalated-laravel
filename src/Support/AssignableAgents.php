<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Policies\TicketPolicy;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * The staff a ticket can be assigned to: agents and admins who can see it.
 *
 * Uses the host's `escalated.authorization.agent_scope` when one is set,
 * otherwise the first 500 users filtered through the staff gates, as the
 * staff API's agent list does.
 */
final class AssignableAgents
{
    /** @return list<array{id: int|string, name: string}> */
    public static function for(Ticket $ticket): array
    {
        $query = Escalated::userQuery();
        $scope = config('escalated.authorization.agent_scope');

        $users = $scope && is_callable($scope) ? $scope($query)->get() : $query->limit(500)->get();

        if (! ($scope && is_callable($scope)) || app(TenantContext::class)->enabled()) {
            $users = $users->filter(fn ($user) => StaffAccess::isStaff($user));
        }

        return $users
            ->filter(fn ($user) => self::canView($user, $ticket))
            ->map(fn ($user) => ['id' => $user->getKey(), 'name' => (string) $user->name])
            ->values()
            ->all();
    }

    /**
     * Whether a staff member can see the ticket: the visibility rules, then
     * the ticket policy's `view`. The bundled `view` knows staff by the gates
     * alone, so it is not asked about someone only `agent_scope` lists.
     */
    public static function canView(Model $agent, Ticket $ticket): bool
    {
        if (! TicketVisibility::agentCanAccess($agent, $ticket)) {
            return false;
        }

        if (! StaffAccess::isStaff($agent)) {
            $policy = Gate::getPolicyFor(Ticket::class);

            if ($policy instanceof TicketPolicy && (new \ReflectionMethod($policy, 'view'))->class === TicketPolicy::class) {
                return true;
            }
        }

        return Gate::forUser($agent)->allows('view', $ticket);
    }
}

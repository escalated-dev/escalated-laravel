<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Policies\TicketPolicy;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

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

        return self::viewers($users, $ticket)
            ->map(fn ($user) => ['id' => $user->getKey(), 'name' => (string) $user->name])
            ->values()
            ->all();
    }

    /**
     * Whether a staff member can see the ticket: the visibility rules, the
     * ticket policy's `view`, then the `ticket.view` permission. Callers pass users the host counts as staff.
     */
    public static function canView(Model $agent, Ticket $ticket): bool
    {
        return self::isVisibleTo($agent, $ticket) && CheckPermission::allows($agent->getKey(), 'ticket.view');
    }

    /** Those of the staff who can see the ticket, with one query for the permission. */
    public static function viewers(Collection $staff, Ticket $ticket): Collection
    {
        return TicketVisibility::forTicket($ticket, fn () => CheckPermission::holders($staff, 'ticket.view')
            ->filter(fn (Model $agent) => self::isVisibleTo($agent, $ticket)));
    }

    private static function isVisibleTo(Model $agent, Ticket $ticket): bool
    {
        return TicketVisibility::agentCanAccess($agent, $ticket)
            && TicketPolicy::viewableByStaff($agent, $ticket);
    }
}

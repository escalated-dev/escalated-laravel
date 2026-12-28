<?php

namespace Escalated\Laravel\Http\Controllers\Concerns;

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Escalated\Laravel\Support\RoutePermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Asks the ticket policy before a panel action, with the abilities the staff
 * API uses, so a policy or Gate::before of the host's applies to both.
 */
trait AuthorizesTickets
{
    protected function authorizeTicket(string $ability, Ticket $ticket): void
    {
        Gate::forUser(request()->user())->authorize($ability, $ticket);
    }

    /** Closing, resolving and reopening need `close` as well as `update`. */
    protected function authorizeStatus(Ticket $ticket, TicketStatus $status): void
    {
        $this->authorizeTicket('update', $ticket);

        if ($ticket->status !== $status && in_array($status->value, RoutePermissions::CLOSING_STATUSES, true)) {
            $this->authorizeTicket('close', $ticket);
        }
    }

    protected function canViewTicket(Ticket $ticket): bool
    {
        return Gate::forUser(request()->user())->allows('view', $ticket);
    }

    /**
     * The links whose other ticket (the `$other` relation) the user may view.
     * That relation is empty for a deleted ticket and for one outside the
     * agent's departments or account, so those are left out too.
     *
     * @param  Collection<int, TicketLink>  $links
     * @return Collection<int, TicketLink>
     */
    protected function viewableLinks(Collection $links, string $other): Collection
    {
        return $links->filter(fn (TicketLink $link) => $link->{$other} && $this->canViewTicket($link->{$other}))->values();
    }

    /** Leave tickets the user may not view out of the loaded links, and so out of related_tickets. */
    protected function hideUnviewableLinks(Ticket $ticket): void
    {
        $ticket->setRelation('linksAsParent', $this->viewableLinks($ticket->linksAsParent, 'childTicket'));
        $ticket->setRelation('linksAsChild', $this->viewableLinks($ticket->linksAsChild, 'parentTicket'));
    }
}

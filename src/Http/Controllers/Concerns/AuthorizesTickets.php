<?php

namespace Escalated\Laravel\Http\Controllers\Concerns;

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\RoutePermissions;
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
}

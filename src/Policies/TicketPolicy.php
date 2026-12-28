<?php

namespace Escalated\Laravel\Policies;

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\TicketVisibility;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

class TicketPolicy
{
    public function viewAny($user): bool
    {
        return $this->canUse($user);
    }

    public function view($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }
        if ($this->isStaff($user)) {
            return true;
        }

        return $ticket->requester_id === $user->getKey()
            && $ticket->requester_type === $user->getMorphClass();
    }

    public function create($user): bool
    {
        return $this->canUse($user);
    }

    public function update($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }

        return $this->isStaff($user);
    }

    public function reply($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }
        if ($this->isStaff($user)) {
            return true;
        }

        return $ticket->requester_id === $user->getKey()
            && $ticket->requester_type === $user->getMorphClass();
    }

    public function addNote($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }

        return $this->isStaff($user);
    }

    public function assign($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }

        return $this->isStaff($user);
    }

    public function close($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }
        if ($this->isStaff($user)) {
            return true;
        }

        $isRequester = $ticket->requester_id === $user->getKey()
            && $ticket->requester_type === $user->getMorphClass();

        return $isRequester && EscalatedSettings::allowCustomerClose();
    }

    private function canUse($user, ?Ticket $ticket = null): bool
    {
        $context = app(TenantContext::class);

        return (! $context->enabled() || ($user instanceof Model && $context->canAccess($user)
            && ($ticket === null || $context->owns($ticket))))
            && ($ticket === null || TicketVisibility::allows($user, $ticket));
    }

    public function delete($user, Ticket $ticket): bool
    {
        return $this->canUse($user, $ticket)
            && (StaffAccess::isAdmin($user) || EmbedConfig::hostAdmits($user));
    }

    /** Staff by the gates, or an admin the host admits to the embedded admin. */
    private function isStaff($user): bool
    {
        return StaffAccess::isStaff($user) || EmbedConfig::hostAdmits($user);
    }
}

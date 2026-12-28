<?php

namespace Escalated\Laravel\Policies;

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\TicketVisibility;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class TicketPolicy
{
    /** @var array{0: Model, 1: Ticket}|null the staff member and ticket viewableByStaff() asks about */
    private static ?array $staffMember = null;

    /**
     * Ask the gate whether someone the host counts as staff may view a ticket.
     *
     * The bundled `view` knows staff by the staff gates alone, so it would
     * refuse a user only `agent_scope` lists. It takes this user's word for
     * this ticket instead; every rule of the host's (Gate::before, a policy's
     * before(), a `view` of its own) is asked as usual and decides first.
     */
    public static function viewableByStaff(Model $user, Ticket $ticket): bool
    {
        $previous = self::$staffMember;
        self::$staffMember = [$user, $ticket];

        try {
            return Gate::forUser($user)->allows('view', $ticket);
        } finally {
            self::$staffMember = $previous;
        }
    }

    public function viewAny($user): bool
    {
        return $this->canUse($user);
    }

    public function view($user, Ticket $ticket): bool
    {
        if (! $this->canUse($user, $ticket)) {
            return false;
        }
        if (self::$staffMember === [$user, $ticket] || $this->isStaff($user)) {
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

<?php

namespace Escalated\Laravel\Notifications\Concerns;

use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications;
use Escalated\Laravel\Support\StaffDirectory;
use Escalated\Laravel\Support\TicketVisibility;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Gate;

trait GuardsTenantNotification
{
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $record = $this->ticket ?? $this->reply ?? null;
        $ticket = $record instanceof Ticket ? $record : $record?->ticket;

        // Everyone but the requester is notified as staff (assignee, follower,
        // mentioned agent), and so is the requester of anything customers do
        // not get. Someone who has left the staff since is not notified.
        if ($ticket && $notifiable instanceof Model
            && ! ($this->isForRequesters() && $ticket->isRequesterIdentity($notifiable->getMorphClass(), $notifiable->getKey()))
            && ! StaffDirectory::includes($notifiable)) {
            return false;
        }
        if (TicketVisibility::restricted($notifiable)) {
            if (! $ticket || ! TicketVisibility::allows($notifiable, $ticket)) {
                return false;
            }
        }
        $context = app(TenantContext::class);
        if (! $context->enabled()) {
            return true;
        }
        $record = $this->ticket ?? $this->reply ?? null;
        if (! $record instanceof Model || ! $context->owns($record)) {
            return false;
        }
        $ticket = $record instanceof Ticket ? $record : $record->ticket;
        if (! $ticket || ! $context->owns($ticket) || ! Ticket::whereKey($ticket->getKey())->exists()) {
            return false;
        }
        $internal = (bool) ($this->reply?->is_internal_note ?? false);
        if ($notifiable instanceof Model) {
            return $context->canAccess($notifiable)
                && $context->resolver()->canReference($notifiable, $context->id())
                && $context->scopeHost($notifiable->newQuery())->whereKey($notifiable->getKey())->exists()
                && Gate::forUser($notifiable)->allows($internal ? 'addNote' : 'view', $ticket);
        }

        if (! $notifiable instanceof AnonymousNotifiable || $channel !== 'mail' || ! $this->isForRequesters()) {
            return false;
        }
        $recipient = $notifiable->routeNotificationFor('mail');

        return is_string($recipient) && is_string($ticket->guest_email)
            && $ticket->guest_email !== '' && strcasecmp($recipient, $ticket->guest_email) === 0;
    }

    /** Whether customers get this notification too: public ticket updates. */
    private function isForRequesters(): bool
    {
        return ($this instanceof Notifications\NewTicketNotification
            || $this instanceof Notifications\TicketReplyNotification
            || $this instanceof Notifications\TicketStatusChangedNotification
            || $this instanceof Notifications\TicketResolvedNotification)
            && ! ($this->reply?->is_internal_note ?? false);
    }
}

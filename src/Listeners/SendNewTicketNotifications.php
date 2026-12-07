<?php

namespace Escalated\Laravel\Listeners;

use Escalated\Laravel\Events\TicketCreated;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Support\ImportContext;
use Illuminate\Support\Facades\Notification;

class SendNewTicketNotifications
{
    public function handle(TicketCreated $event): void
    {
        if (ImportContext::isImporting()) {
            return;
        }

        $ticket = $event->ticket;

        // Notify the requester, or the guest at their email address
        if ($guestEmail = $ticket->guestNotificationEmail()) {
            Notification::route('mail', $guestEmail)->notify(new NewTicketNotification($ticket));
        } elseif ($requester = $ticket->requester) {
            $requester->notify(new NewTicketNotification($ticket));
        }

        // Notify assigned agent if any
        if ($ticket->assigned_to && $assignee = $ticket->assignee) {
            $assignee->notify(new NewTicketNotification($ticket));
        }
    }
}

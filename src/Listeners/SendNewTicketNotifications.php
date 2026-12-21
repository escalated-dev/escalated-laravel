<?php

namespace Escalated\Laravel\Listeners;

use Escalated\Laravel\Events\TicketCreated;
use Escalated\Laravel\Models\Ticket;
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

        $this->notifyRequester($ticket, new NewTicketNotification($ticket));

        // Notify assigned agent if any
        if ($ticket->assigned_to && $assignee = $ticket->assignee) {
            $assignee->notify(new NewTicketNotification($ticket));
        }
    }

    /**
     * A live chat that becomes an ordinary ticket (Ticket::booted). Its
     * new-ticket email was muted while it was live, so the requester gets
     * it now, by email only: the in-app copy went out when it opened.
     */
    public function afterLiveChat(Ticket $ticket): void
    {
        if (! ImportContext::isImporting()) {
            $this->notifyRequester($ticket, new NewTicketNotification($ticket, mailOnly: true));
        }
    }

    /** The requester, or the guest at their email address. */
    private function notifyRequester(Ticket $ticket, NewTicketNotification $notification): void
    {
        if ($guestEmail = $ticket->guestNotificationEmail()) {
            Notification::route('mail', $guestEmail)->notify($notification);
        } elseif ($requester = $ticket->requester) {
            $requester->notify($notification);
        }
    }
}

<?php

namespace Escalated\Laravel\Notifications\Concerns;

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Route;

/**
 * Customer notifications that also go to a guest: an on-demand mail route
 * for the ticket's guest email, with no account behind it.
 */
trait MailsGuests
{
    /** A guest has no account, so only the mail channel reaches them. */
    protected function channelsFor(object $notifiable): array
    {
        $channels = config('escalated.notifications.channels', ['mail', 'database']);

        return $notifiable instanceof AnonymousNotifiable
            ? array_values(array_intersect($channels, ['mail']))
            : $channels;
    }

    /**
     * The signed-in customer page, or for a guest the guest lookup page,
     * where they prove their email and open the ticket. A guest link is a
     * short-lived grant (GuestAccess) and issuing one would revoke the
     * guest's open session, so none is put in mail.
     */
    protected function ticketUrl(object $notifiable, Ticket $ticket): ?string
    {
        if (! $notifiable instanceof AnonymousNotifiable) {
            return url(config('escalated.routes.prefix').'/'.$ticket->reference);
        }

        return Route::has('escalated.guest.tickets.create') && EscalatedSettings::guestTicketsEnabled()
            ? route('escalated.guest.tickets.create')
            : null;
    }
}

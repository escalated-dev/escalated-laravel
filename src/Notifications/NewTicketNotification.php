<?php

namespace Escalated\Laravel\Notifications;

use Escalated\Laravel\Mail\NotificationThreading;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\Concerns\GuardsTenantNotification;
use Escalated\Laravel\Notifications\Concerns\MailsGuests;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewTicketNotification extends Notification implements ShouldQueue
{
    use GuardsTenantNotification, MailsGuests, Queueable;

    /**
     * $mailOnly sends just the email: for a live chat that became an
     * ordinary ticket, whose in-app notification went out when it opened.
     */
    public function __construct(public Ticket $ticket, public bool $mailOnly = false) {}

    public function via(object $notifiable): array
    {
        $channels = $this->channelsFor($notifiable, muteMail: $this->ticket->is_live_chat);

        return $this->mailOnly ? array_values(array_intersect($channels, ['mail'])) : $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ticket = $this->ticket;
        $url = $this->ticketUrl($notifiable, $ticket);

        return (new MailMessage)
            ->subject(__('escalated::notifications.new_ticket.subject', [
                'reference' => $ticket->reference,
                'subject' => $ticket->subject,
            ]))
            ->markdown('escalated::emails.new-ticket', [
                'agentReplyHint' => NotificationThreading::usesAgentReplyAddress($ticket, $notifiable),
                'ticket' => $ticket,
                'url' => $url,
                'logoUrl' => EscalatedSettings::get('email_logo_url'),
                'accentColor' => EscalatedSettings::get('email_accent_color', '#2d3748'),
                'footerText' => EscalatedSettings::get('email_footer_text'),
            ])
            ->withSymfonyMessage(function ($message) use ($ticket, $notifiable) {
                NotificationThreading::applyAnchor($message, $ticket, notifiable: $notifiable);
            });
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'new_ticket',
            'ticket_id' => $this->ticket->id,
            'reference' => $this->ticket->reference,
            'subject' => $this->ticket->subject,
        ];
    }
}

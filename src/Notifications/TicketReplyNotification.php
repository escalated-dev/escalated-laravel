<?php

namespace Escalated\Laravel\Notifications;

use Escalated\Laravel\Mail\NotificationThreading;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Notifications\Concerns\GuardsTenantNotification;
use Escalated\Laravel\Notifications\Concerns\MailsGuests;
use Escalated\Laravel\Services\TicketReads;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TicketReplyNotification extends Notification implements ShouldQueue
{
    use GuardsTenantNotification, MailsGuests, Queueable;

    public function __construct(public Reply $reply) {}

    public function via(object $notifiable): array
    {
        $channels = $this->channelsFor($notifiable, muteMail: (bool) $this->reply->ticket?->is_live_chat);

        // Staff get an in-app notification only for the customer's replies.
        if (! $this->isForRequester($notifiable) && ! TicketReads::isCustomerSide($this->reply)) {
            $channels = array_values(array_diff($channels, ['database']));
        }

        return $channels;
    }

    private function isForRequester(object $notifiable): bool
    {
        return $notifiable instanceof Model
            && (bool) $this->reply->ticket?->isRequesterIdentity($notifiable->getMorphClass(), $notifiable->getKey());
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ticket = $this->reply->ticket;
        $url = $this->ticketUrl($notifiable, $ticket);

        return (new MailMessage)
            ->subject(__('escalated::notifications.ticket_reply.subject', [
                'reference' => $ticket->reference,
                'subject' => $ticket->subject,
            ]))
            ->markdown('escalated::emails.reply', [
                'agentReplyHint' => NotificationThreading::usesAgentReplyAddress($ticket, $notifiable),
                'ticket' => $ticket,
                'reply' => $this->reply,
                'url' => $url,
                'logoUrl' => EscalatedSettings::get('email_logo_url'),
                'accentColor' => EscalatedSettings::get('email_accent_color', '#2d3748'),
                'footerText' => EscalatedSettings::get('email_footer_text'),
            ])
            ->withSymfonyMessage(function ($message) use ($ticket, $notifiable) {
                NotificationThreading::applyThread($message, $ticket, (int) $this->reply->id, $this->isSystemReply(), $notifiable);
            });
    }

    /**
     * A reply with no author that a workflow or the system wrote. Replies
     * from agents, customers and guests are a person's words and are not
     * marked auto-generated.
     */
    private function isSystemReply(): bool
    {
        $metadata = (array) ($this->reply->metadata ?? []);

        return $this->reply->author_id === null
            && (isset($metadata['workflow_id']) || ! empty($metadata['system_note']));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ticket_reply',
            'ticket_id' => $this->reply->ticket_id,
            'reply_id' => $this->reply->id,
            'reference' => $this->reply->ticket->reference ?? null,
        ];
    }
}

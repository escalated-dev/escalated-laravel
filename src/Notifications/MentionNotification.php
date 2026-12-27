<?php

namespace Escalated\Laravel\Notifications;

use Escalated\Laravel\Mail\MarkdownText;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Notifications\Concerns\GuardsTenantNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MentionNotification extends Notification implements ShouldQueue
{
    use GuardsTenantNotification, Queueable;

    public function __construct(public Reply $reply) {}

    public function via(object $notifiable): array
    {
        return config('escalated.notifications.channels', ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ticket = $this->reply->ticket;
        $authorName = $this->reply->author?->name ?? 'Someone';
        $url = url(config('escalated.routes.prefix', 'support').'/agent/tickets/'.$ticket->reference);

        return (new MailMessage)
            ->subject("You were mentioned in ticket #{$ticket->reference}")
            ->greeting(MarkdownText::inline("Hello {$notifiable->name},"))
            ->line(MarkdownText::inline("{$authorName} mentioned you in ticket #{$ticket->reference}: {$ticket->subject}"))
            ->action('View Ticket', $url)
            ->line('Thank you for using our support system.');
    }

    public function toArray(object $notifiable): array
    {
        $ticket = $this->reply->ticket;

        return [
            'type' => 'mention',
            'ticket_id' => $ticket->id,
            'reply_id' => $this->reply->id,
            'reference' => $ticket->reference ?? null,
            'mentioned_by' => $this->reply->author?->name ?? 'Someone',
        ];
    }
}

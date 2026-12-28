<?php

namespace Escalated\Laravel\Notifications;

use Escalated\Laravel\Mail\MarkdownText;
use Escalated\Laravel\Mail\NotificationThreading;
use Escalated\Laravel\Mail\QuotedReply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\Concerns\GuardsTenantNotification;
use Escalated\Laravel\Support\InboundEmailSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A workflow's send_notification action: an email to the staff on a ticket.
 * Mail only, since the in-app feed lists a fixed set of notification types.
 */
class WorkflowNotification extends Notification implements ShouldQueue
{
    use GuardsTenantNotification, Queueable;

    public function __construct(
        public Ticket $ticket,
        public string $workflowName,
        public string $body,
    ) {}

    public function via(object $notifiable): array
    {
        return array_values(array_intersect(config('escalated.notifications.channels', ['mail', 'database']), ['mail']));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ticket = $this->ticket;
        $url = url(config('escalated.routes.prefix').'/agent/tickets/'.$ticket->reference);

        $mail = (new MailMessage)->subject("[{$ticket->reference}] {$ticket->subject}");

        if (InboundEmailSettings::replyMarkerEnabled()) {
            $mail->line(QuotedReply::markerLine());
        }
        if (NotificationThreading::usesAgentReplyAddress($ticket, $notifiable)) {
            $mail->line(__('escalated::emails.agent_reply_hint'));
        }

        $mail->line(MarkdownText::inline("Workflow \"{$this->workflowName}\" sent this about ticket {$ticket->reference}: {$ticket->subject}"));

        if ($this->body !== '') {
            $mail->line(MarkdownText::block($this->body));
        }

        return $mail->action('View Ticket', $url)
            ->withSymfonyMessage(function ($message) use ($ticket, $notifiable) {
                NotificationThreading::applyThread($message, $ticket, notifiable: $notifiable);
            });
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'workflow_notification',
            'ticket_id' => $this->ticket->id,
            'reference' => $this->ticket->reference,
            'workflow' => $this->workflowName,
            'body' => $this->body,
        ];
    }
}

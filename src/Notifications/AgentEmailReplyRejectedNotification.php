<?php

namespace Escalated\Laravel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a staff member that their emailed reply did not post, and why.
 *
 * Sent only to the address stored on their account, never to the From
 * address of the rejected message, and marked auto-generated so an
 * out-of-office responder does not answer it. It carries no signed
 * Reply-To, so replying to it cannot post on a ticket.
 */
class AgentEmailReplyRejectedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $reference  The ticket reference, or "#{id}" when the ticket is gone.
     * @param  string  $reason  One of the InboundEmailService::REJECT_* codes that notify.
     */
    public function __construct(
        public string $reference,
        public string $reason,
        public ?string $ticketUrl = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('escalated::emails.agent_reply_rejected.subject', ['reference' => $this->reference]))
            ->line(__('escalated::emails.agent_reply_rejected.intro', [
                'reference' => $this->reference,
                'reason' => __('escalated::emails.agent_reply_rejected.reasons.'.$this->reason),
            ]))
            ->line(__('escalated::emails.agent_reply_rejected.next_step'));

        if ($this->ticketUrl !== null) {
            $mail->action(__('escalated::emails.agent_reply_rejected.button'), $this->ticketUrl);
        }

        return $mail->withSymfonyMessage(function ($message) {
            $message->getHeaders()->remove('Auto-Submitted');
            $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
        });
    }
}

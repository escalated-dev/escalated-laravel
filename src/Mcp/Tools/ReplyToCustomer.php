<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Support\ReplySource;

/**
 * A public reply the customer receives, as the agent. Off unless the admin
 * turns on mcp_allow_customer_replies.
 */
class ReplyToCustomer extends McpTool
{
    public function __construct(protected TicketService $tickets) {}

    public function name(): string
    {
        return 'reply_to_customer';
    }

    public function title(): string
    {
        return 'Reply to the customer';
    }

    public function description(): string
    {
        return 'Send a public reply on a ticket, as you. The customer receives it (usually by email), so only send text you have confirmed with the person you are helping.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The reply text the customer will receive (plain text).'],
        ];
    }

    protected function required(): array
    {
        return ['reference', 'body'];
    }

    public function rules(): array
    {
        return [
            'reference' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:65535'],
        ];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
    }

    public function enabled(): bool
    {
        return McpSettings::allowCustomerReplies();
    }

    public function disabledMessage(): string
    {
        return 'Replying to customers from an AI assistant is turned off by your Escalated admin. Use add_internal_note to leave the reply as an internal note, and a person can send it from the ticket page.';
    }

    public function permissionsFor(array $arguments): array
    {
        return ['reply.create'];
    }

    public function handle(array $arguments, mixed $user): array
    {
        $ticket = $this->findTicket($arguments['reference'], $user);
        $this->authorize('reply', $ticket, $user, "You may not reply on ticket {$ticket->reference}.");

        $reply = ReplySource::tag('mcp', fn () => $this->tickets->reply($ticket, $user, $arguments['body']));

        return [
            'reference' => $ticket->reference,
            'reply' => TicketPresenter::message($ticket, $reply->loadMissing('author')),
            'message' => "Reply sent on {$ticket->reference}.",
        ];
    }
}

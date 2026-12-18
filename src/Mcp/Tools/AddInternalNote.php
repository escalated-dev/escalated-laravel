<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\ReplySource;

/** An internal note, as the agent, through the same service as the agent UI. */
class AddInternalNote extends McpTool
{
    public function __construct(protected TicketService $tickets) {}

    public function name(): string
    {
        return 'add_internal_note';
    }

    public function title(): string
    {
        return 'Add an internal note';
    }

    public function description(): string
    {
        return 'Add an internal note to a ticket, as you. Internal notes are seen by agents only, never by the customer. Use this for summaries, findings and draft replies for a person to review.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The note text (plain text).'],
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
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function permissionsFor(array $arguments): array
    {
        return ['reply.create_internal'];
    }

    public function handle(array $arguments, mixed $user): array
    {
        $ticket = $this->findTicket($arguments['reference'], $user);
        $this->authorize('addNote', $ticket, $user, "You may not add notes to ticket {$ticket->reference}.");

        $note = ReplySource::tag('mcp', fn () => $this->tickets->addNote($ticket, $user, $arguments['body']));

        return [
            'reference' => $ticket->reference,
            'note' => TicketPresenter::message($ticket, $note->loadMissing('author')),
            'message' => "Internal note added to {$ticket->reference}.",
        ];
    }
}

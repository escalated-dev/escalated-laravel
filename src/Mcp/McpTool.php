<?php

namespace Escalated\Laravel\Mcp;

use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Gate;

/**
 * One MCP tool. Tools run as the agent who owns the token: ticket lookups go
 * through the Ticket visibility scope and the ticket policy, and writes go
 * through the same services as the agent UI.
 */
abstract class McpTool
{
    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /**
     * JSON Schema properties of the arguments object.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function properties(): array;

    /** @return list<string> */
    protected function required(): array
    {
        return [];
    }

    /**
     * Laravel validation rules for the arguments.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * Run the tool. Returns the structured result (a JSON object).
     *
     * @param  array<string, mixed>  $arguments  validated
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    abstract public function handle(array $arguments, mixed $user): array;

    /**
     * MCP tool annotations (readOnlyHint, destructiveHint, idempotentHint,
     * openWorldHint). Hints only: clients must not rely on them.
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /** Whether the admin settings offer this tool. Off: not listed, and a call fails with disabledMessage(). */
    public function enabled(): bool
    {
        return true;
    }

    public function disabledMessage(): string
    {
        return "The {$this->name()} tool is turned off by your Escalated admin.";
    }

    /**
     * The permission slugs a call with these arguments needs while roles &
     * permissions is on.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public function permissionsFor(array $arguments): array
    {
        return ['ticket.view'];
    }

    /**
     * Whether tools/list shows the tool to an agent with these permissions.
     *
     * @param  list<string>  $granted
     */
    public function visibleWith(array $granted): bool
    {
        return array_diff($this->permissionsFor([]), $granted) === [];
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $this->properties() ?: new \stdClass,
            'additionalProperties' => false,
        ];

        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => ['title' => $this->title(), ...$this->annotations()],
        ];
    }

    /**
     * The ticket with this reference (ESC-1042) or id, if the agent may see
     * it. A ticket that does not exist and one the agent may not see get the
     * same answer, so a call cannot tell them apart.
     *
     * @throws ToolException
     */
    protected function findTicket(string $reference, mixed $user): Ticket
    {
        $reference = ltrim(trim($reference), '#');
        $ticket = null;

        if ($reference !== '') {
            $ticket = Ticket::query()->where('reference', $reference)->first()
                ?? (strtoupper($reference) !== $reference
                    ? Ticket::query()->where('reference', strtoupper($reference))->first()
                    : null)
                ?? (ctype_digit($reference) ? Ticket::query()->find((int) $reference) : null);
        }

        if (! $ticket || ! Gate::forUser($user)->allows('view', $ticket)) {
            throw new ToolException("Ticket {$reference} was not found, or you do not have access to it.");
        }

        return $ticket;
    }

    /** @throws ToolException */
    protected function authorize(string $ability, Ticket $ticket, mixed $user, string $message): void
    {
        if (! Gate::forUser($user)->allows($ability, $ticket)) {
            throw new ToolException($message);
        }
    }
}

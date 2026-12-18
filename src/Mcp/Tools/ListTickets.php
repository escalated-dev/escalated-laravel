<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Mcp\ToolException;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\TicketService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ListTickets extends McpTool
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public function __construct(protected TicketService $tickets) {}

    public function name(): string
    {
        return 'list_tickets';
    }

    public function title(): string
    {
        return 'List tickets';
    }

    public function description(): string
    {
        return 'List support tickets you can see, most recently active first. Filter by status, by tickets assigned to you, unassigned tickets, department or a search term. Snoozed tickets are left out. Returns summaries; call get_ticket for the conversation.';
    }

    protected function properties(): array
    {
        return [
            'status' => [
                'type' => 'string',
                'enum' => array_column(TicketStatus::cases(), 'value'),
                'description' => 'Only tickets with this status.',
            ],
            'assigned_to_me' => ['type' => 'boolean', 'description' => 'Only tickets assigned to you.'],
            'unassigned' => ['type' => 'boolean', 'description' => 'Only tickets with no assignee.'],
            'department' => ['type' => 'string', 'description' => 'Department name, slug or id.'],
            'search' => ['type' => 'string', 'description' => 'Words to match in the subject, reference or requester.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many tickets to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(array_column(TicketStatus::cases(), 'value'))],
            'assigned_to_me' => ['sometimes', 'boolean'],
            'unassigned' => ['sometimes', 'boolean'],
            'department' => ['sometimes', 'string', 'max:255'],
            'search' => ['sometimes', 'string', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function handle(array $arguments, mixed $user): array
    {
        if (Gate::forUser($user)->denies('viewAny', Ticket::class)) {
            throw new ToolException('You may not list tickets.');
        }

        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $filters = [
            'sort_by' => 'updated_at',
            'sort_dir' => 'desc',
            'per_page' => $limit,
        ];

        if (! empty($arguments['status'])) {
            $filters['status'] = $arguments['status'];
        }
        if (! empty($arguments['assigned_to_me'])) {
            $filters['assigned_to'] = $user->getKey();
        }
        if (! empty($arguments['unassigned'])) {
            $filters['unassigned'] = true;
        }
        if (isset($arguments['department']) && trim($arguments['department']) !== '') {
            $filters['department_id'] = $this->departmentId(trim($arguments['department']));
        }
        if (isset($arguments['search']) && trim($arguments['search']) !== '') {
            $filters['search'] = trim($arguments['search']);
        }

        $page = $this->tickets->list($filters);
        $tickets = collect($page->items())->map(fn (Ticket $ticket) => TicketPresenter::summary($ticket))->values()->all();

        return [
            'tickets' => $tickets,
            'count' => count($tickets),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    /** @throws ToolException */
    protected function departmentId(string $department): int
    {
        $match = Department::query()
            ->where(fn ($query) => $query->where('name', $department)->orWhere('slug', $department)
                ->when(ctype_digit($department), fn ($q) => $q->orWhere('id', (int) $department)))
            ->value('id')
            ?? Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($department)])->value('id');

        if ($match === null) {
            throw new ToolException("No department named \"{$department}\".");
        }

        return (int) $match;
    }
}

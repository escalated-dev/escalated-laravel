<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Enums\ActivityType;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\CustomFieldValue;
use Escalated\Laravel\Models\DelayedAction;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Scopes\TicketVisibilityScope;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\Workflow;
use Escalated\Laravel\Models\WorkflowLog;
use Escalated\Laravel\Notifications\WorkflowNotification;
use Escalated\Laravel\Support\OutboundUrlGuard;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\TicketAccounts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class WorkflowEngine
{
    /**
     * How many workflow events may nest for one ticket. Actions run by a
     * workflow raise events of their own (a status change raises
     * ticket.status_changed, any write raises ticket.updated), and those may
     * run further workflows, but only to this depth.
     */
    public const MAX_DEPTH = 3;

    /** Requester and department fields a condition may read when the config lists none. */
    private const CONDITION_FIELDS = [
        'requester' => ['id', 'name', 'email'],
        'department' => ['id', 'name', 'slug', 'description', 'is_active'],
    ];

    /**
     * Events whose workflows are running, per ticket, innermost last.
     *
     * @var array<string, list<string>>
     */
    protected static array $running = [];

    /**
     * Process all active workflows for a given event and ticket.
     *
     * Re-entrancy guard: while the workflows for an event are running on a
     * ticket, the same event on the same ticket does not run them again (a
     * ticket.updated workflow that writes the ticket would otherwise trigger
     * itself without end), and nesting stops at MAX_DEPTH.
     */
    public function processEvent(string $event, Ticket $ticket, array $context = []): void
    {
        $key = (string) $ticket->getKey();
        $stack = static::$running[$key] ?? [];

        if (in_array($event, $stack, true) || count($stack) >= static::MAX_DEPTH) {
            Log::debug('Escalated workflow event skipped: already running for this ticket', [
                'ticket_id' => $ticket->getKey(),
                'event' => $event,
                'running' => $stack,
            ]);

            return;
        }

        static::$running[$key][] = $event;

        try {
            $workflows = Workflow::active()->forEvent($event)->get();

            foreach ($workflows as $workflow) {
                $this->runWorkflow($workflow, $ticket, $event, $context);
            }
        } finally {
            array_pop(static::$running[$key]);

            if (static::$running[$key] === []) {
                unset(static::$running[$key]);
            }
        }
    }

    protected function systemActions(): SystemTicketActions
    {
        return app(SystemTicketActions::class);
    }

    /**
     * Run a single workflow against a ticket, logging the result.
     */
    protected function runWorkflow(Workflow $workflow, Ticket $ticket, string $event, array $context = []): void
    {
        $startedAt = now();

        $log = WorkflowLog::create([
            'workflow_id' => $workflow->id,
            'ticket_id' => $ticket->id,
            'trigger_event' => $event,
            'conditions_matched' => false,
            'actions_executed' => [],
            'started_at' => $startedAt,
        ]);

        try {
            $matched = $this->evaluateConditions($workflow->conditions ?? [], $ticket);
            $log->update(['conditions_matched' => $matched]);

            if ($matched) {
                $this->executeActions($workflow, $ticket, $workflow->actions ?? []);

                $workflow->increment('trigger_count');
                $workflow->update(['last_triggered_at' => now()]);
            }

            $log->update(['completed_at' => now()]);
        } catch (\Throwable $e) {
            $log->update([
                'error' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            Log::warning('Escalated workflow failed', [
                'workflow_id' => $workflow->id,
                'ticket_id' => $ticket->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Evaluate condition groups against a ticket.
     */
    public function evaluateConditions(array $conditions, Ticket $ticket): bool
    {
        $group = $this->normalizeConditions($conditions);

        if ($group === null) {
            return false;
        }

        [$match, $rules] = $group;

        if (empty($rules)) {
            return true;
        }

        foreach ($rules as $rule) {
            $result = is_array($rule) && $this->evaluateRule($rule, $ticket);

            if ($match === 'any' && $result) {
                return true;
            }

            if ($match === 'all' && ! $result) {
                return false;
            }
        }

        return $match === 'all';
    }

    /**
     * Read stored conditions as [match, rules].
     *
     * The canonical shape (workflow-admin-contract) is `{"all": [...]}` or
     * `{"any": [...]}`. Also read: a flat list, treated as all, and the legacy
     * Laravel `{"match": "all"|"any", "rules": [...]}`.
     *
     * Any other non-empty object returns null and matches no ticket. Reading an
     * unrecognised shape as "no rules" would run the workflow on every ticket.
     *
     * @return array{0: string, 1: array}|null
     */
    protected function normalizeConditions(array $conditions): ?array
    {
        if (array_is_list($conditions)) {
            return ['all', $conditions];
        }

        if (array_key_exists('all', $conditions)) {
            return ['all', (array) ($conditions['all'] ?? [])];
        }

        if (array_key_exists('any', $conditions)) {
            return ['any', (array) ($conditions['any'] ?? [])];
        }

        if (array_key_exists('rules', $conditions) || array_keys($conditions) === ['match']) {
            $match = ($conditions['match'] ?? 'all') === 'any' ? 'any' : 'all';

            return [$match, (array) ($conditions['rules'] ?? [])];
        }

        return null;
    }

    /**
     * Evaluate a single condition rule.
     */
    protected function evaluateRule(array $rule, Ticket $ticket): bool
    {
        $field = $rule['field'] ?? '';
        $operator = $rule['operator'] ?? 'equals';
        $value = $rule['value'] ?? null;

        $actual = $this->resolveFieldValue($field, $ticket);

        if ($field === 'account') {
            $identity = TicketAccounts::identity($value);

            return match ($operator) {
                'equals' => $identity !== null && $actual === $identity,
                'not_equals' => $identity !== null && $actual !== $identity,
                'is_empty' => $actual === null,
                'is_not_empty' => $actual !== null,
                default => false,
            };
        }

        return $this->compareValues($actual, $operator, $value);
    }

    /**
     * Resolve the actual value of a condition field from a ticket.
     */
    public function resolveFieldValue(string $field, Ticket $ticket): mixed
    {
        if (Str::startsWith($field, 'department.')) {
            return $this->relatedFieldValue('department', Str::after($field, 'department.'), $ticket->department);
        }

        if (Str::startsWith($field, 'requester.')) {
            $sub = Str::after($field, 'requester.');
            $requester = $ticket->requester;

            if ($requester) {
                return $this->relatedFieldValue('requester', $sub, $requester);
            }

            if (! $this->mayReadField('requester', $sub)) {
                return null;
            }
            if ($sub === 'email') {
                return $ticket->guest_email;
            }
            if ($sub === 'name') {
                return $ticket->guest_name;
            }

            return null;
        }

        if (Str::startsWith($field, 'custom_field.')) {
            $fieldName = Str::after($field, 'custom_field.');

            return $this->getCustomFieldValue($ticket, $fieldName);
        }

        if (Str::startsWith($field, 'sla.')) {
            $sub = Str::after($field, 'sla.');

            return match ($sub) {
                'breached' => $ticket->sla_first_response_breached || $ticket->sla_resolution_breached,
                'warning' => $ticket->first_response_due_at?->diffInMinutes(now(), false) < 0
                    && $ticket->first_response_due_at?->diffInMinutes(now(), false) > -30,
                default => null,
            };
        }

        return match ($field) {
            'account' => TicketAccounts::identity(['type' => $ticket->account_type, 'id' => $ticket->account_id]),
            'account_type' => $ticket->account_type,
            'account_id' => $ticket->account_id,
            'status' => $ticket->status instanceof TicketStatus ? $ticket->status->value : $ticket->status,
            'priority' => $ticket->priority instanceof TicketPriority ? $ticket->priority->value : $ticket->priority,
            'type' => $ticket->ticket_type,
            'channel' => $ticket->channel?->value ?? $ticket->channel,
            'tags' => $ticket->tags->pluck('name')->toArray(),
            'assigned_to' => $ticket->assigned_to,
            'department_id' => $ticket->department_id,
            'subject' => $ticket->subject,
            'hours_since_created' => $ticket->created_at ? $ticket->created_at->diffInHours(now()) : 0,
            'hours_since_updated' => $ticket->updated_at ? $ticket->updated_at->diffInHours(now()) : 0,
            'hours_since_assigned' => $ticket->assigned_to && $ticket->updated_at
                ? $ticket->updated_at->diffInHours(now())
                : 0,
            'reply_count' => $ticket->replies()->where('is_internal_note', false)->count(),
            'is_first_reply' => $ticket->replies()->where('is_internal_note', false)->count() <= 1,
            default => in_array($field, ['subject', 'description', 'ticket_type', 'channel'])
                ? ($ticket->{$field} ?? null)
                : null,
        };
    }

    /**
     * A field of the ticket's requester or department, when it is listed in
     * `escalated.workflows.condition_fields`. The requester is a host model,
     * so any other name, and any attribute the model hides, reads as null.
     */
    protected function relatedFieldValue(string $relation, string $field, ?Model $model): mixed
    {
        if ($model === null || ! $this->mayReadField($relation, $field) || in_array($field, $model->getHidden(), true)) {
            return null;
        }

        return $model->getAttribute($field);
    }

    protected function mayReadField(string $relation, string $field): bool
    {
        return in_array($field, (array) config("escalated.workflows.condition_fields.{$relation}", self::CONDITION_FIELDS[$relation]), true);
    }

    protected function getCustomFieldValue(Ticket $ticket, string $fieldName): mixed
    {
        $cfv = CustomFieldValue::whereHas('customField', function ($q) use ($fieldName) {
            $q->where('name', $fieldName);
        })
            ->where('entity_type', $ticket->getMorphClass())
            ->where('entity_id', $ticket->id)
            ->first();

        return $cfv?->value;
    }

    /**
     * Compare actual value against expected using operator.
     */
    public function compareValues(mixed $actual, string $operator, mixed $expected): bool
    {
        return match ($operator) {
            'equals' => $this->looseEquals($actual, $expected),
            'not_equals' => ! $this->looseEquals($actual, $expected),
            'contains' => $this->valueContains($actual, $expected),
            'not_contains' => ! $this->valueContains($actual, $expected),
            'starts_with' => is_string($actual) && is_string($expected) && str_starts_with($actual, $expected),
            'ends_with' => is_string($actual) && is_string($expected) && str_ends_with($actual, $expected),
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'not_in' => is_array($expected) && ! in_array($actual, $expected, false),
            'greater_than' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'less_than' => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            // greater_than_or_equal / less_than_or_equal are the legacy names.
            'greater_or_equal', 'greater_than_or_equal' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            'less_or_equal', 'less_than_or_equal' => is_numeric($actual) && is_numeric($expected) && $actual <= $expected,
            'is_empty' => empty($actual),
            'is_not_empty' => ! empty($actual),
            'matches' => is_string($actual) && is_string($expected) && $this->safeRegexMatch($expected, $actual),
            default => false,
        };
    }

    protected function looseEquals(mixed $actual, mixed $expected): bool
    {
        if (is_bool($actual)) {
            return $actual === filter_var($expected, FILTER_VALIDATE_BOOLEAN);
        }

        return (string) $actual === (string) $expected;
    }

    protected function valueContains(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual)) {
            return in_array($expected, $actual, false);
        }

        if (is_string($actual) && is_string($expected)) {
            return str_contains($actual, $expected);
        }

        return false;
    }

    /**
     * Safely execute a regex match with validation and ReDoS protection.
     */
    protected function safeRegexMatch(string $pattern, string $subject): bool
    {
        // Validate pattern compiles without errors
        if (@preg_match($pattern, '') === false) {
            return false;
        }

        // Set a PCRE backtrack limit to prevent ReDoS
        $oldLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '10000');
        $result = @preg_match($pattern, $subject);
        ini_set('pcre.backtrack_limit', $oldLimit);

        return (bool) $result;
    }

    /**
     * Execute an ordered list of actions sequentially.
     */
    public function executeActions(Workflow $workflow, Ticket $ticket, array $actions): void
    {
        foreach ($actions as $index => $action) {
            if (($action['type'] ?? '') === 'delay') {
                $minutes = $this->delayMinutes($action['value'] ?? null);
                $remaining = array_slice($actions, $index + 1);

                DelayedAction::create([
                    'workflow_id' => $workflow->id,
                    'ticket_id' => $ticket->id,
                    'action' => $action,
                    'remaining_actions' => $remaining,
                    'execute_at' => now()->addMinutes($minutes),
                ]);

                return;
            }

            $this->executeAction($workflow, $ticket, $action);
            $ticket->refresh();
        }
    }

    /**
     * The builder sends delay minutes as a scalar; older workflows stored
     * `{"minutes": n}`.
     */
    protected function delayMinutes(mixed $value): int
    {
        $minutes = is_array($value) ? ($value['minutes'] ?? 0) : $value;

        return is_numeric($minutes) ? max(0, (int) $minutes) : 0;
    }

    /**
     * Execute a single action on a ticket.
     */
    public function executeAction(Workflow $workflow, Ticket $ticket, array $action): void
    {
        $type = $action['type'] ?? '';
        $value = $action['value'] ?? null;

        match ($type) {
            'assign_agent' => $this->actionAssignAgent($ticket, $value),
            'change_status' => $this->actionChangeStatus($ticket, $value),
            'change_priority' => $this->actionChangePriority($ticket, $value),
            'add_tag' => $this->actionAddTag($ticket, $value),
            'remove_tag' => $this->actionRemoveTag($ticket, $value),
            // move_department and add_internal_note are the legacy names.
            'set_department', 'move_department' => $this->actionMoveDepartment($ticket, $value),
            'add_note', 'add_internal_note' => $this->actionAddInternalNote($ticket, $value, $workflow),
            'insert_canned_reply' => $this->actionInsertCannedReply($ticket, $value, $workflow),
            'send_notification' => $this->actionSendNotification($ticket, $value, $workflow),
            'send_webhook' => $this->actionSendWebhook($ticket, $value),
            'apply_macro' => $this->actionApplyMacro($ticket, $value),
            'close_ticket' => $this->actionCloseTicket($ticket),
            'snooze_ticket' => $this->actionSnoozeTicket($ticket, $value),
            'add_follower' => $this->actionAddFollower($ticket, $value),
            default => Log::warning("Escalated workflow: unknown action type '{$type}'", [
                'workflow_id' => $workflow->id,
                'ticket_id' => $ticket->id,
            ]),
        };
    }

    protected function actionAssignAgent(Ticket $ticket, mixed $value): void
    {
        if (is_array($value)) {
            $agentId = $value['agent_id'] ?? null;
            $strategy = $value['strategy'] ?? null;

            if ($strategy === 'least_busy') {
                $agentId = $this->findLeastBusyAgent($ticket);
            } elseif ($strategy === 'round_robin') {
                $agentId = $this->findRoundRobinAgent($ticket);
            }

            if ($agentId) {
                $this->systemActions()->assign($ticket, $agentId, ['workflow' => true]);
            }
        } else {
            $this->systemActions()->assign($ticket, $value, ['workflow' => true]);
        }
    }

    /**
     * Add a host-app user as a follower of the ticket. The value is a host
     * user key; it is trimmed and skipped when empty/"0", mirroring
     * assign_agent. Ticket::follow() uses syncWithoutDetaching, so adding the
     * same follower twice is a harmless no-op.
     */
    protected function actionAddFollower(Ticket $ticket, mixed $value): void
    {
        $userId = is_array($value) ? ($value['user_id'] ?? null) : $value;
        $userId = is_string($userId) ? trim($userId) : $userId;

        if ($userId === null || $userId === '' || $userId === '0' || $userId === 0) {
            return;
        }

        $ticket->follow($userId);
    }

    protected function findLeastBusyAgent(Ticket $ticket): int|string|null
    {
        $agents = $this->assignmentCandidates($ticket);
        $counts = Ticket::query()->withoutGlobalScope(TicketVisibilityScope::class)->whereIn('assigned_to', $agents->modelKeys())
            ->whereNotIn('status', [TicketStatus::Resolved->value, TicketStatus::Closed->value])
            ->selectRaw('assigned_to, COUNT(*) as aggregate')->groupBy('assigned_to')
            ->pluck('aggregate', 'assigned_to');

        return $agents->sortBy(fn ($agent) => (int) ($counts[$agent->getKey()] ?? 0))->first()?->getKey();
    }

    protected function findRoundRobinAgent(Ticket $ticket): int|string|null
    {
        $lastAssigned = Ticket::withoutGlobalScope(TicketVisibilityScope::class)
            ->where('department_id', $ticket->department_id)
            ->whereNotNull('assigned_to')
            ->latest('updated_at')
            ->first()?->assigned_to;
        $agents = $this->assignmentCandidates($ticket);
        $index = $agents->search(fn ($agent) => (string) $agent->getKey() === (string) $lastAssigned);

        return ($index === false ? $agents->first() : ($agents->get($index + 1) ?? $agents->first()))?->getKey();
    }

    /**
     * The agents a strategy picks from (AssignmentService::candidates), in
     * key order.
     */
    protected function assignmentCandidates(Ticket $ticket): Collection
    {
        return app(AssignmentService::class)->candidates($ticket)
            ->filter(fn ($agent) => StaffAccess::isAgent($agent))
            ->sortBy(fn ($agent) => $agent->getKey())
            ->values();
    }

    protected function actionChangeStatus(Ticket $ticket, mixed $value): void
    {
        $this->systemActions()->changeStatus($ticket, $value, ['workflow' => true]);
    }

    protected function actionChangePriority(Ticket $ticket, mixed $value): void
    {
        $this->systemActions()->changePriority($ticket, $value, ['workflow' => true]);
    }

    protected function actionAddTag(Ticket $ticket, mixed $value): void
    {
        $tag = Tag::firstOrCreate(['name' => $value], [
            'color' => '#6B7280',
        ]);

        $ticket->tags()->syncWithoutDetaching([$tag->id]);
    }

    protected function actionRemoveTag(Ticket $ticket, mixed $value): void
    {
        $tag = Tag::where('name', $value)->first();

        if ($tag) {
            $ticket->tags()->detach($tag->id);
        }
    }

    protected function actionMoveDepartment(Ticket $ticket, mixed $value): void
    {
        // The builder sends the id as a string, e.g. "4".
        $this->systemActions()->changeDepartment($ticket, $value, ['workflow' => true]);
    }

    protected function actionAddInternalNote(Ticket $ticket, mixed $value, Workflow $workflow): void
    {
        $body = is_string($value) ? $value : ($value['body'] ?? '');

        $ticket->replies()->create([
            'body' => $this->interpolateVariables($body, $ticket),
            'is_internal_note' => true,
            'is_pinned' => false,
            'metadata' => ['system_note' => true, 'workflow_id' => $workflow->id],
        ]);
    }

    /**
     * Post a public reply with `{{field}}` templates filled in.
     *
     * A workflow has no author, so, like add_note, the reply has none and
     * records the workflow in its metadata. ProcessWorkflows reads that marker
     * so the reply does not trigger reply.created workflows, which could
     * otherwise answer their own reply forever.
     */
    protected function actionInsertCannedReply(Ticket $ticket, mixed $value, Workflow $workflow): void
    {
        $body = is_string($value) ? $value : (is_array($value) ? (string) ($value['body'] ?? '') : '');
        $body = $this->interpolateVariables($body, $ticket);

        if (trim($body) === '') {
            return;
        }

        $ticket->replies()->create([
            'body' => $body,
            'is_internal_note' => false,
            'is_pinned' => false,
            'type' => 'reply',
            'metadata' => ['workflow_id' => $workflow->id],
        ]);

        $ticket->logActivity(ActivityType::Replied, null, ['workflow_id' => $workflow->id]);
    }

    /**
     * Email the ticket's assignee and the staff following it. The value is
     * the message, with `{{field}}` templates filled in; older workflows
     * stored `{"message": ...}`. Customers following the ticket are skipped:
     * the message is written for staff.
     */
    protected function actionSendNotification(Ticket $ticket, mixed $value, Workflow $workflow): void
    {
        $message = is_string($value) ? $value : (is_array($value) ? (string) ($value['message'] ?? '') : '');
        $message = trim((string) $this->interpolateVariables($message, $ticket));

        $recipients = collect([$ticket->assignee()->first()])
            ->merge($ticket->followers()->get())
            ->filter(fn ($user) => StaffAccess::isStaff($user))
            ->unique(fn ($user) => $user->getKey())
            ->values();

        if ($recipients->isEmpty()) {
            Log::info('Escalated workflow notification has no staff to notify', [
                'workflow_id' => $workflow->id,
                'ticket_id' => $ticket->id,
            ]);

            return;
        }

        Notification::send($recipients, new WorkflowNotification($ticket, (string) $workflow->name, $message));
    }

    protected function actionSendWebhook(Ticket $ticket, mixed $value): void
    {
        // The builder sends the URL as a scalar; older workflows stored
        // `{"url", "payload"}`.
        if (is_string($value)) {
            $value = ['url' => trim($value), 'payload' => $this->defaultWebhookPayload($ticket)];
        }

        if (! is_array($value)) {
            return;
        }

        $url = $value['url'] ?? null;

        if (! is_string($url) || $url === '') {
            return;
        }

        // http(s) to a public address only, to prevent SSRF.
        $guard = app(OutboundUrlGuard::class);
        $address = $guard->publicAddressFor($url, fn (string $host) => $this->resolveHost($host));

        if ($address === null) {
            Log::warning('Escalated workflow: webhook blocked - URL does not resolve to a public address', ['url' => $url]);

            return;
        }

        $payload = $value['payload'] ?? [];
        $payload = $this->interpolateVariables($payload, $ticket);

        try {
            Http::timeout(10)->withoutRedirecting()->withOptions($guard->connectTo($url, $address))->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('Escalated workflow webhook failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Interpolate template variables in a payload.
     */
    public function interpolateVariables(mixed $data, Ticket $ticket): mixed
    {
        if (is_string($data)) {
            // `{{entity.field}}` (ticket, agent, department), plus the contract's
            // `{{field}}` for a ticket field. One pass, so substituted text is
            // never itself read as a template.
            return preg_replace_callback('/\{\{(\w+)(?:\.(\w+))?\}\}/', function ($matches) use ($ticket) {
                if (! isset($matches[2])) {
                    return $this->templateFieldValue($matches[1], $ticket) ?? $matches[0];
                }

                $entity = $matches[1];
                $field = $matches[2];

                return match ($entity) {
                    'ticket' => match ($field) {
                        'reference' => $ticket->reference ?? '',
                        'subject' => $ticket->subject ?? '',
                        'status' => $ticket->status instanceof TicketStatus ? $ticket->status->value : ($ticket->status ?? ''),
                        'priority' => $ticket->priority instanceof TicketPriority ? $ticket->priority->value : ($ticket->priority ?? ''),
                        'id' => (string) $ticket->id,
                        default => '',
                    },
                    'agent' => match ($field) {
                        'name' => $ticket->assignee?->name ?? '',
                        'email' => $ticket->assignee?->email ?? '',
                        'id' => (string) ($ticket->assigned_to ?? ''),
                        default => '',
                    },
                    'department' => match ($field) {
                        'name' => $ticket->department?->name ?? '',
                        'id' => (string) ($ticket->department_id ?? ''),
                        default => '',
                    },
                    default => $matches[0],
                };
            }, $data);
        }

        if (is_array($data)) {
            return array_map(fn ($item) => $this->interpolateVariables($item, $ticket), $data);
        }

        return $data;
    }

    /**
     * The value of a `{{field}}` placeholder: a condition field, or the
     * ticket's id or reference. Unknown names return null, so the placeholder
     * is left as written.
     */
    protected function templateFieldValue(string $field, Ticket $ticket): ?string
    {
        if (in_array($field, ['id', 'reference'], true)) {
            return (string) ($ticket->{$field} ?? '');
        }

        $fields = ['status', 'priority', 'ticket_type', 'channel', 'subject', 'description', 'tags', 'department_id', 'assigned_to'];

        if (! in_array($field, $fields, true)) {
            return null;
        }

        $value = $this->resolveFieldValue($field, $ticket);

        return is_array($value) ? implode(', ', $value) : (string) ($value ?? '');
    }

    /**
     * What a scalar-URL send_webhook posts: enough for the receiver to find the ticket.
     */
    protected function defaultWebhookPayload(Ticket $ticket): array
    {
        return [
            'ticket' => [
                'id' => $ticket->id,
                'reference' => $ticket->reference,
                'subject' => $ticket->subject,
                'status' => $this->resolveFieldValue('status', $ticket),
                'priority' => $this->resolveFieldValue('priority', $ticket),
            ],
        ];
    }

    /**
     * Resolve a webhook host for the SSRF check. Separate so tests need not hit DNS.
     */
    protected function resolveHost(string $host): string
    {
        return gethostbyname($host);
    }

    protected function actionApplyMacro(Ticket $ticket, mixed $value): void
    {
        $macroId = is_array($value) ? ($value['macro_id'] ?? null) : $value;

        if (! $macroId) {
            return;
        }

        $macro = Macro::find($macroId);

        if (! $macro) {
            return;
        }

        foreach ($macro->orderedActions() as $action) {
            $type = $action['type'] ?? null;
            $actionValue = $action['value'] ?? null;

            $context = ['workflow' => true, 'macro_id' => $macro->getKey()];

            match ($type) {
                'status' => $this->systemActions()->changeStatus($ticket, $actionValue, $context),
                'priority' => $this->systemActions()->changePriority($ticket, $actionValue, $context),
                'assign' => $this->systemActions()->assign($ticket, $actionValue, $context),
                'tags' => $ticket->tags()->syncWithoutDetaching($this->macroTagIds((array) $actionValue)),
                'department' => $this->systemActions()->changeDepartment($ticket, $actionValue, $context),
                default => null,
            };

            $ticket->refresh();
        }
    }

    /** The macro form stores tag ids. Macros made for workflows may hold tag names, also numeric ones. */
    private function macroTagIds(array $values): array
    {
        $values = collect($values)->map(fn ($value) => (string) $value);
        $ids = Tag::whereKey($values->filter(fn ($value) => (string) (int) $value === $value)->values()->all())->pluck('id');

        return $ids->merge(Tag::whereIn('name', $values->diff($ids)->values()->all())->pluck('id'))->all();
    }

    protected function actionCloseTicket(Ticket $ticket): void
    {
        $this->systemActions()->changeStatus($ticket, TicketStatus::Closed, ['workflow' => true, 'action' => 'close_ticket']);

        DelayedAction::where('ticket_id', $ticket->id)
            ->pending()
            ->update(['cancelled' => true]);
    }

    protected function actionSnoozeTicket(Ticket $ticket, mixed $value): void
    {
        $hours = is_array($value) ? ($value['hours'] ?? 1) : (int) $value;

        $ticket->update([
            'snoozed_until' => now()->addHours($hours),
        ]);
    }

    /**
     * Dry-run a workflow against a ticket.
     */
    public function dryRun(Workflow $workflow, Ticket $ticket): array
    {
        $matched = $this->evaluateConditions($workflow->conditions ?? [], $ticket);

        return [
            'conditions_matched' => $matched,
            'condition_details' => $this->evaluateConditionDetails($workflow->conditions ?? [], $ticket),
            'actions' => $matched ? ($workflow->actions ?? []) : [],
        ];
    }

    protected function evaluateConditionDetails(array $conditions, Ticket $ticket): array
    {
        $rules = $this->normalizeConditions($conditions)[1] ?? [];
        $details = [];

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $field = $rule['field'] ?? '';
            $actual = $this->resolveFieldValue($field, $ticket);
            $passed = $this->evaluateRule($rule, $ticket);

            $details[] = [
                'field' => $field,
                'operator' => $rule['operator'] ?? 'equals',
                'expected' => $rule['value'] ?? null,
                'actual' => $actual,
                'passed' => $passed,
            ];
        }

        return $details;
    }
}

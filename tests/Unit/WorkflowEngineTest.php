<?php

use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\DelayedAction;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\Workflow;
use Escalated\Laravel\Models\WorkflowLog;
use Escalated\Laravel\Notifications\WorkflowNotification;
use Escalated\Laravel\Services\WorkflowEngine;
use Escalated\Laravel\Support\OutboundUrlGuard;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->engine = app(WorkflowEngine::class);
});

function engineTestWorkflow(array $attributes = []): Workflow
{
    return Workflow::create(array_merge([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ], $attributes));
}

// --- Condition Evaluation ---

it('evaluates empty conditions as true', function () {
    $ticket = Ticket::factory()->create();

    expect($this->engine->evaluateConditions([], $ticket))->toBeTrue();
});

it('evaluates conditions with match all', function () {
    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Open,
        'priority' => TicketPriority::High,
    ]);

    $conditions = [
        'match' => 'all',
        'rules' => [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'open'],
            ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
        ],
    ];

    expect($this->engine->evaluateConditions($conditions, $ticket))->toBeTrue();
});

it('fails match all when one condition fails', function () {
    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Open,
        'priority' => TicketPriority::Low,
    ]);

    $conditions = [
        'match' => 'all',
        'rules' => [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'open'],
            ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
        ],
    ];

    expect($this->engine->evaluateConditions($conditions, $ticket))->toBeFalse();
});

it('evaluates conditions with match any', function () {
    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Open,
        'priority' => TicketPriority::Low,
    ]);

    $conditions = [
        'match' => 'any',
        'rules' => [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'open'],
            ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
        ],
    ];

    expect($this->engine->evaluateConditions($conditions, $ticket))->toBeTrue();
});

// --- Operators ---

it('supports equals operator', function () {
    expect($this->engine->compareValues('open', 'equals', 'open'))->toBeTrue();
    expect($this->engine->compareValues('open', 'equals', 'closed'))->toBeFalse();
});

it('supports not_equals operator', function () {
    expect($this->engine->compareValues('open', 'not_equals', 'closed'))->toBeTrue();
    expect($this->engine->compareValues('open', 'not_equals', 'open'))->toBeFalse();
});

it('supports contains operator for strings', function () {
    expect($this->engine->compareValues('billing issue', 'contains', 'billing'))->toBeTrue();
    expect($this->engine->compareValues('billing issue', 'contains', 'refund'))->toBeFalse();
});

it('supports contains operator for arrays', function () {
    expect($this->engine->compareValues(['billing', 'vip'], 'contains', 'billing'))->toBeTrue();
    expect($this->engine->compareValues(['billing', 'vip'], 'contains', 'refund'))->toBeFalse();
});

it('supports not_contains operator', function () {
    expect($this->engine->compareValues('billing issue', 'not_contains', 'refund'))->toBeTrue();
    expect($this->engine->compareValues('billing issue', 'not_contains', 'billing'))->toBeFalse();
});

it('supports in operator', function () {
    expect($this->engine->compareValues('high', 'in', ['high', 'urgent']))->toBeTrue();
    expect($this->engine->compareValues('low', 'in', ['high', 'urgent']))->toBeFalse();
});

it('supports not_in operator', function () {
    expect($this->engine->compareValues('low', 'not_in', ['high', 'urgent']))->toBeTrue();
    expect($this->engine->compareValues('high', 'not_in', ['high', 'urgent']))->toBeFalse();
});

it('supports greater_than operator', function () {
    expect($this->engine->compareValues(5, 'greater_than', 3))->toBeTrue();
    expect($this->engine->compareValues(2, 'greater_than', 3))->toBeFalse();
});

it('supports less_than operator', function () {
    expect($this->engine->compareValues(2, 'less_than', 3))->toBeTrue();
    expect($this->engine->compareValues(5, 'less_than', 3))->toBeFalse();
});

it('supports greater_than_or_equal operator', function () {
    expect($this->engine->compareValues(3, 'greater_than_or_equal', 3))->toBeTrue();
    expect($this->engine->compareValues(4, 'greater_than_or_equal', 3))->toBeTrue();
    expect($this->engine->compareValues(2, 'greater_than_or_equal', 3))->toBeFalse();
});

it('supports less_than_or_equal operator', function () {
    expect($this->engine->compareValues(3, 'less_than_or_equal', 3))->toBeTrue();
    expect($this->engine->compareValues(2, 'less_than_or_equal', 3))->toBeTrue();
    expect($this->engine->compareValues(4, 'less_than_or_equal', 3))->toBeFalse();
});

it('supports is_empty operator', function () {
    expect($this->engine->compareValues(null, 'is_empty', null))->toBeTrue();
    expect($this->engine->compareValues('', 'is_empty', null))->toBeTrue();
    expect($this->engine->compareValues('something', 'is_empty', null))->toBeFalse();
});

it('supports is_not_empty operator', function () {
    expect($this->engine->compareValues('something', 'is_not_empty', null))->toBeTrue();
    expect($this->engine->compareValues(null, 'is_not_empty', null))->toBeFalse();
});

it('supports matches (regex) operator', function () {
    expect($this->engine->compareValues('BILLING-123', 'matches', '/^BILLING-\d+$/'))->toBeTrue();
    expect($this->engine->compareValues('SUPPORT-123', 'matches', '/^BILLING-\d+$/'))->toBeFalse();
});

// --- Field Resolution ---

it('resolves status field', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);

    expect($this->engine->resolveFieldValue('status', $ticket))->toBe('open');
});

it('resolves priority field', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Urgent]);

    expect($this->engine->resolveFieldValue('priority', $ticket))->toBe('urgent');
});

it('resolves subject field', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Test subject']);

    expect($this->engine->resolveFieldValue('subject', $ticket))->toBe('Test subject');
});

it('resolves tags field', function () {
    $ticket = Ticket::factory()->create();
    $tag = Tag::create(['name' => 'billing', 'color' => '#000']);
    $ticket->tags()->attach($tag);

    expect($this->engine->resolveFieldValue('tags', $ticket))->toContain('billing');
});

it('resolves hours_since_created field', function () {
    $ticket = Ticket::factory()->create([
        'created_at' => now()->subHours(5),
    ]);

    $value = $this->engine->resolveFieldValue('hours_since_created', $ticket);
    expect($value)->toBeGreaterThanOrEqual(4);
});

it('resolves assigned_to field', function () {
    $ticket = Ticket::factory()->create(['assigned_to' => 42]);

    expect($this->engine->resolveFieldValue('assigned_to', $ticket))->toBe(42);
});

it('resolves reply_count field', function () {
    $ticket = Ticket::factory()->create();
    $ticket->replies()->create([
        'body' => 'test reply',
        'is_internal_note' => false,
    ]);

    expect($this->engine->resolveFieldValue('reply_count', $ticket))->toBe(1);
});

it('resolves department.name field', function () {
    $department = Department::create(['name' => 'Support', 'description' => 'Support department']);
    $ticket = Ticket::factory()->create(['department_id' => $department->id]);

    expect($this->engine->resolveFieldValue('department.name', $ticket))->toBe('Support');
});

it('resolves sla.breached field', function () {
    $ticket = Ticket::factory()->breachedSla()->create();

    expect($this->engine->resolveFieldValue('sla.breached', $ticket))->toBeTrue();
});

// --- Action Execution ---

it('executes change_status action', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'change_status',
        'value' => 'in_progress',
    ]);

    expect($ticket->fresh()->status)->toBe(TicketStatus::InProgress);
});

it('executes change_priority action', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'change_priority',
        'value' => 'urgent',
    ]);

    expect($ticket->fresh()->priority)->toBe(TicketPriority::Urgent);
});

it('executes add_tag action', function () {
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'add_tag',
        'value' => 'escalated-billing',
    ]);

    expect($ticket->fresh()->tags->pluck('name')->toArray())->toContain('escalated-billing');
});

it('executes add_follower action', function () {
    $ticket = Ticket::factory()->create();
    $follower = $this->createTestUser();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'add_follower',
        'value' => $follower->getKey(),
    ]);

    expect($ticket->fresh()->isFollowedBy($follower->getKey()))->toBeTrue();

    // Idempotent: following again must not create a duplicate pivot row.
    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'add_follower',
        'value' => $follower->getKey(),
    ]);

    expect($ticket->followers()->count())->toBe(1);
});

it('skips add_follower with an empty user id', function () {
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, ['type' => 'add_follower', 'value' => '']);
    $this->engine->executeAction($workflow, $ticket, ['type' => 'add_follower', 'value' => '0']);

    expect($ticket->followers()->count())->toBe(0);
});

it('executes remove_tag action', function () {
    $ticket = Ticket::factory()->create();
    $tag = Tag::create(['name' => 'remove-me', 'color' => '#000']);
    $ticket->tags()->attach($tag);

    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'remove_tag',
        'value' => 'remove-me',
    ]);

    expect($ticket->fresh()->tags->pluck('name')->toArray())->not->toContain('remove-me');
});

it('executes assign_agent action with agent_id', function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent);
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'assign_agent',
        'value' => ['agent_id' => $agent->id],
    ]);

    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
});

it('executes move_department action', function () {
    $dept = Department::create(['name' => 'Billing', 'description' => '']);
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'move_department',
        'value' => ['department_id' => $dept->id],
    ]);

    expect($ticket->fresh()->department_id)->toBe($dept->id);
});

it('executes add_internal_note action', function () {
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'add_internal_note',
        'value' => 'Auto-escalated by workflow',
    ]);

    expect($ticket->replies()->where('is_internal_note', true)->count())->toBe(1);
    expect($ticket->replies()->first()->body)->toBe('Auto-escalated by workflow');
});

it('executes close_ticket action', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'close_ticket',
        'value' => null,
    ]);

    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('executes snooze_ticket action', function () {
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Test',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'snooze_ticket',
        'value' => ['hours' => 4],
    ]);

    expect($ticket->fresh()->snoozed_until)->not->toBeNull();
});

// --- Delayed Actions ---

it('creates a delayed action on delay type', function () {
    $ticket = Ticket::factory()->create();
    $workflow = Workflow::create([
        'name' => 'Delayed',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $actions = [
        ['type' => 'change_status', 'value' => 'in_progress'],
        ['type' => 'delay', 'value' => ['minutes' => 120]],
        ['type' => 'change_priority', 'value' => 'urgent'],
    ];

    $this->engine->executeActions($workflow, $ticket, $actions);

    // First action should have executed
    expect($ticket->fresh()->status)->toBe(TicketStatus::InProgress);

    // Delayed action should be created
    expect(DelayedAction::count())->toBe(1);
    $delayed = DelayedAction::first();
    expect($delayed->remaining_actions)->toHaveCount(1);
    expect($delayed->remaining_actions[0]['type'])->toBe('change_priority');
    expect($delayed->executed)->toBeFalse();
    expect($delayed->cancelled)->toBeFalse();
});

// --- Event Processing ---

it('processes an event and creates workflow log', function () {
    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Open,
        'priority' => TicketPriority::High,
    ]);

    $workflow = Workflow::create([
        'name' => 'Auto-escalate',
        'trigger_event' => 'ticket.created',
        'conditions' => [
            'match' => 'all',
            'rules' => [
                ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
            ],
        ],
        'actions' => [
            ['type' => 'add_tag', 'value' => 'high-priority'],
        ],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    expect(WorkflowLog::count())->toBe(1);
    $log = WorkflowLog::first();
    expect($log->conditions_matched)->toBeTrue();
    expect($log->workflow_id)->toBe($workflow->id);
    expect($log->ticket_id)->toBe($ticket->id);
    expect($log->error)->toBeNull();

    // Workflow trigger count should have incremented
    expect($workflow->fresh()->trigger_count)->toBe(1);
});

it('does not execute actions for disabled workflows', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);

    Workflow::create([
        'name' => 'Disabled',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [
            ['type' => 'change_priority', 'value' => 'urgent'],
        ],
        'is_active' => false,
        'position' => 0,
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    expect(WorkflowLog::count())->toBe(0);
});

it('does not execute actions when conditions do not match', function () {
    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Open,
        'priority' => TicketPriority::Low,
    ]);

    Workflow::create([
        'name' => 'High only',
        'trigger_event' => 'ticket.created',
        'conditions' => [
            'match' => 'all',
            'rules' => [
                ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
            ],
        ],
        'actions' => [
            ['type' => 'add_tag', 'value' => 'should-not-appear'],
        ],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    $log = WorkflowLog::first();
    expect($log->conditions_matched)->toBeFalse();
    expect($ticket->fresh()->tags)->toHaveCount(0);
});

it('logs errors when action execution fails', function () {
    $ticket = Ticket::factory()->create();

    Workflow::create([
        'name' => 'Bad workflow',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [
            ['type' => 'send_webhook', 'value' => ['url' => 'http://invalid.test/hook', 'payload' => []]],
        ],
        'is_active' => true,
        'position' => 0,
    ]);

    // Should not throw
    $this->engine->processEvent('ticket.created', $ticket);

    expect(WorkflowLog::count())->toBe(1);
});

// --- Variable Interpolation ---

it('interpolates ticket variables in webhook payload', function () {
    $ticket = Ticket::factory()->create([
        'subject' => 'Billing Issue',
        'reference' => 'ESC-00042',
    ]);

    $result = $this->engine->interpolateVariables(
        'Ticket {{ticket.reference}}: {{ticket.subject}}',
        $ticket
    );

    expect($result)->toBe('Ticket ESC-00042: Billing Issue');
});

it('interpolates agent variables', function () {
    $agent = $this->createAgent(['name' => 'John Smith']);
    $ticket = Ticket::factory()->create(['assigned_to' => $agent->id]);

    $result = $this->engine->interpolateVariables(
        'Assigned to {{agent.name}}',
        $ticket
    );

    expect($result)->toBe('Assigned to John Smith');
});

it('interpolates nested arrays in payload', function () {
    $ticket = Ticket::factory()->create([
        'reference' => 'ESC-00099',
        'subject' => 'Test',
    ]);

    $result = $this->engine->interpolateVariables(
        ['text' => 'Ticket: {{ticket.reference}}', 'subject' => '{{ticket.subject}}'],
        $ticket
    );

    expect($result['text'])->toBe('Ticket: ESC-00099');
    expect($result['subject'])->toBe('Test');
});

// --- Dry Run ---

it('performs dry run without executing actions', function () {
    $ticket = Ticket::factory()->create([
        'priority' => TicketPriority::High,
    ]);

    $workflow = Workflow::create([
        'name' => 'Dry run test',
        'trigger_event' => 'ticket.created',
        'conditions' => [
            'match' => 'all',
            'rules' => [
                ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
            ],
        ],
        'actions' => [
            ['type' => 'add_tag', 'value' => 'test-tag'],
        ],
        'is_active' => true,
        'position' => 0,
    ]);

    $result = $this->engine->dryRun($workflow, $ticket);

    expect($result['conditions_matched'])->toBeTrue();
    expect($result['condition_details'])->toHaveCount(1);
    expect($result['condition_details'][0]['passed'])->toBeTrue();
    expect($result['actions'])->toHaveCount(1);

    // Tag should NOT have been applied (dry run)
    expect($ticket->fresh()->tags)->toHaveCount(0);
});

// --- Edge Cases ---

it('handles workflow with no actions gracefully', function () {
    $ticket = Ticket::factory()->create();

    Workflow::create([
        'name' => 'No actions',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    expect(WorkflowLog::count())->toBe(1);
});

it('handles unknown action types gracefully', function () {
    $ticket = Ticket::factory()->create(['priority' => 'low']);
    $workflow = Workflow::create([
        'name' => 'Unknown action',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [
            ['type' => 'nonexistent_action', 'value' => 'whatever'],
            ['type' => 'change_priority', 'value' => 'high'],
        ],
        'is_active' => true,
        'position' => 0,
    ]);

    $this->engine->executeActions($workflow, $ticket, $workflow->actions);
    expect($ticket->fresh()->priority->value)->toBe('high');
});

// --- workflow-admin-contract: canonical conditions ---

it('matches a canonical all group only when every condition matches', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Refund for order 42', 'priority' => TicketPriority::High]);

    expect($this->engine->evaluateConditions(['all' => [
        ['field' => 'subject', 'operator' => 'contains', 'value' => 'Refund'],
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
    ]], $ticket))->toBeTrue();

    expect($this->engine->evaluateConditions(['all' => [
        ['field' => 'subject', 'operator' => 'contains', 'value' => 'Refund'],
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'low'],
    ]], $ticket))->toBeFalse();
});

it('matches a canonical any group when at least one condition matches', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Refund for order 42', 'priority' => TicketPriority::High]);

    expect($this->engine->evaluateConditions(['any' => [
        ['field' => 'subject', 'operator' => 'contains', 'value' => 'password'],
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
    ]], $ticket))->toBeTrue();

    expect($this->engine->evaluateConditions(['any' => [
        ['field' => 'subject', 'operator' => 'contains', 'value' => 'password'],
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'low'],
    ]], $ticket))->toBeFalse();
});

it('treats a flat list of conditions as all', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Refund for order 42', 'priority' => TicketPriority::High]);

    expect($this->engine->evaluateConditions([
        ['field' => 'subject', 'operator' => 'contains', 'value' => 'Refund'],
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'low'],
    ], $ticket))->toBeFalse();

    expect($this->engine->evaluateConditions([
        ['field' => 'priority', 'operator' => 'equals', 'value' => 'high'],
    ], $ticket))->toBeTrue();
});

it('treats an empty canonical group as matching every ticket', function () {
    $ticket = Ticket::factory()->create();

    expect($this->engine->evaluateConditions(['all' => []], $ticket))->toBeTrue()
        ->and($this->engine->evaluateConditions(['any' => []], $ticket))->toBeTrue();
});

it('does not match a conditions object in a shape it does not recognise', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);

    // The builder's pre-contract shape. Reading it as "no rules" would run the
    // workflow's actions on every ticket.
    expect($this->engine->evaluateConditions([
        'match' => 'all',
        'conditions' => [['field' => 'priority', 'operator' => 'equals', 'value' => 'high']],
    ], $ticket))->toBeFalse();
});

it('does not run actions when a canonical all condition does not match', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Cannot log in', 'priority' => TicketPriority::Low]);

    engineTestWorkflow([
        'conditions' => ['all' => [['field' => 'subject', 'operator' => 'contains', 'value' => 'refund']]],
        'actions' => [['type' => 'change_priority', 'value' => 'urgent']],
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    expect(WorkflowLog::sole()->conditions_matched)->toBeFalse()
        ->and($ticket->fresh()->priority)->toBe(TicketPriority::Low);
});

it('reports condition details in a dry run of canonical conditions', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::High]);
    $workflow = engineTestWorkflow([
        'conditions' => ['all' => [['field' => 'priority', 'operator' => 'equals', 'value' => 'high']]],
        'actions' => [['type' => 'add_tag', 'value' => 'x']],
    ]);

    $result = $this->engine->dryRun($workflow, $ticket);

    expect($result['conditions_matched'])->toBeTrue()
        ->and($result['condition_details'])->toHaveCount(1)
        ->and($result['condition_details'][0]['passed'])->toBeTrue();
});

// --- workflow-admin-contract: operators and fields ---

it('supports starts_with and ends_with operators', function () {
    expect($this->engine->compareValues('Refund request', 'starts_with', 'Refund'))->toBeTrue()
        ->and($this->engine->compareValues('Refund request', 'starts_with', 'request'))->toBeFalse()
        ->and($this->engine->compareValues('Refund request', 'ends_with', 'request'))->toBeTrue()
        ->and($this->engine->compareValues('Refund request', 'ends_with', 'Refund'))->toBeFalse()
        ->and($this->engine->compareValues(null, 'starts_with', 'Refund'))->toBeFalse();
});

it('supports greater_or_equal and less_or_equal operators', function () {
    // The builder sends every value as a string.
    expect($this->engine->compareValues(24, 'greater_or_equal', '24'))->toBeTrue()
        ->and($this->engine->compareValues(25, 'greater_or_equal', '24'))->toBeTrue()
        ->and($this->engine->compareValues(23, 'greater_or_equal', '24'))->toBeFalse()
        ->and($this->engine->compareValues(24, 'less_or_equal', '24'))->toBeTrue()
        ->and($this->engine->compareValues(23, 'less_or_equal', '24'))->toBeTrue()
        ->and($this->engine->compareValues(25, 'less_or_equal', '24'))->toBeFalse();
});

it('resolves the department_id, ticket_type and description fields', function () {
    $department = Department::create(['name' => 'Billing', 'description' => '']);
    $ticket = Ticket::factory()->create([
        'department_id' => $department->id,
        'ticket_type' => 'incident',
        'description' => 'The printer is on fire',
    ]);

    expect($this->engine->resolveFieldValue('department_id', $ticket))->toEqual($department->id)
        ->and($this->engine->resolveFieldValue('ticket_type', $ticket))->toBe('incident')
        ->and($this->engine->resolveFieldValue('description', $ticket))->toBe('The printer is on fire')
        ->and($this->engine->evaluateConditions(['all' => [
            ['field' => 'department_id', 'operator' => 'equals', 'value' => (string) $department->id],
        ]], $ticket))->toBeTrue();
});

// --- workflow-admin-contract: actions ---

it('executes set_department with the scalar department id the builder sends', function () {
    $department = Department::create(['name' => 'Billing', 'description' => '']);
    $ticket = Ticket::factory()->create();

    $this->engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'set_department',
        'value' => (string) $department->id,
    ]);

    expect($ticket->fresh()->department_id)->toEqual($department->id);
});

it('executes add_note as an internal note with field templates filled in', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Refund for order 42', 'priority' => TicketPriority::High]);
    $workflow = engineTestWorkflow();

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'add_note',
        'value' => 'Routed "{{subject}}" at {{priority}} priority; {{nonsense}} stays',
    ]);

    $note = $ticket->replies()->sole();
    expect($note->is_internal_note)->toBeTrue()
        ->and($note->body)->toBe('Routed "Refund for order 42" at high priority; {{nonsense}} stays')
        ->and($note->metadata['workflow_id'])->toEqual($workflow->id);
});

it('executes insert_canned_reply as a public reply', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Refund for order 42']);
    $workflow = engineTestWorkflow();

    $this->engine->executeAction($workflow, $ticket, [
        'type' => 'insert_canned_reply',
        'value' => 'Thanks, we have your request about {{subject}}.',
    ]);

    $reply = $ticket->replies()->sole();
    expect($reply->is_internal_note)->toBeFalse()
        ->and($reply->type)->toBe('reply')
        ->and($reply->body)->toBe('Thanks, we have your request about Refund for order 42.')
        ->and($reply->metadata['workflow_id'])->toEqual($workflow->id)
        ->and($ticket->activities()->where('type', 'replied')->count())->toBe(1);
});

it('skips insert_canned_reply with an empty body', function () {
    $ticket = Ticket::factory()->create();

    $this->engine->executeAction(engineTestWorkflow(), $ticket, ['type' => 'insert_canned_reply', 'value' => '  ']);

    expect($ticket->replies()->count())->toBe(0);
});

it('does not re-run workflows for a reply that a workflow wrote', function () {
    $ticket = Ticket::factory()->create();
    engineTestWorkflow([
        'trigger_event' => 'ticket.replied',
        'conditions' => ['all' => []],
        'actions' => [['type' => 'insert_canned_reply', 'value' => 'We got your message.']],
    ]);

    // A customer reply fires ReplyCreated -> ticket.replied. The canned reply
    // the workflow writes must not fire the same workflow again.
    $ticket->replies()->create(['body' => 'Any update?', 'is_internal_note' => false]);

    expect($ticket->replies()->count())->toBe(2)
        ->and($ticket->replies()->where('body', 'We got your message.')->count())->toBe(1);
});

it('reads delay minutes from the scalar value the builder sends', function () {
    $this->travelTo(Carbon::parse('2026-09-13 10:00:00'));
    $ticket = Ticket::factory()->create();

    $this->engine->executeActions(engineTestWorkflow(), $ticket, [
        ['type' => 'delay', 'value' => '90'],
        ['type' => 'add_tag', 'value' => 'later'],
    ]);

    $delayed = DelayedAction::sole();
    expect($delayed->execute_at->toDateTimeString())->toBe('2026-09-13 11:30:00')
        ->and($delayed->remaining_actions)->toHaveCount(1)
        ->and($ticket->fresh()->tags)->toHaveCount(0);
});

it('posts send_webhook to the scalar URL the builder sends', function () {
    Http::fake();
    $engine = new class extends WorkflowEngine
    {
        protected function resolveHost(string $host): string
        {
            return '93.184.215.14';
        }
    };
    $ticket = Ticket::factory()->create();

    $engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'send_webhook',
        'value' => 'https://hooks.example.com/escalated',
    ]);

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://hooks.example.com/escalated'
        && $request['ticket']['id'] === $ticket->id);
});

it('still blocks a scalar send_webhook URL that resolves to a private address', function () {
    Http::fake();
    $engine = new class extends WorkflowEngine
    {
        protected function resolveHost(string $host): string
        {
            return '10.0.0.5';
        }
    };

    $engine->executeAction(engineTestWorkflow(), Ticket::factory()->create(), [
        'type' => 'send_webhook',
        'value' => 'https://intranet.example.com/hook',
    ]);

    Http::assertNothingSent();
});

it('processes workflows in position order', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);

    Workflow::create([
        'name' => 'Second',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [
            ['type' => 'change_priority', 'value' => 'urgent'],
        ],
        'is_active' => true,
        'position' => 2,
    ]);

    Workflow::create([
        'name' => 'First',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [
            ['type' => 'change_priority', 'value' => 'high'],
        ],
        'is_active' => true,
        'position' => 1,
    ]);

    $this->engine->processEvent('ticket.created', $ticket);

    // Last workflow to run wins (position 2)
    expect($ticket->fresh()->priority)->toBe(TicketPriority::Urgent);
});

it('picks least_busy and round_robin agents from the ticket department only', function (string $strategy) {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    $outsider = $this->createAgent(['email' => 'outsider@example.com']);
    $member = $this->createAgent(['email' => 'member@example.com']);
    $department = Department::factory()->create();
    $department->agents()->attach($member->id);
    $ticket = Ticket::factory()->create(['department_id' => $department->id]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'assign_agent',
        'value' => ['strategy' => $strategy],
    ]);

    expect($ticket->fresh()->assigned_to)->toBe($member->id);
})->with(['least_busy', 'round_robin']);

it('skips department agents who cannot see the ticket', function (string $strategy) {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    config(['escalated.accounts.scope_agents' => true]);
    $member = $this->createAgent(['email' => 'member@example.com']);
    $department = Department::factory()->create();
    $department->agents()->attach($member->id);
    $ticket = Ticket::factory()->create(['department_id' => $department->id]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'assign_agent',
        'value' => ['strategy' => $strategy],
    ]);

    expect($ticket->fresh()->assigned_to)->toBeNull();
})->with(['least_busy', 'round_robin']);

it('picks from every agent who can see a ticket with no department', function (string $strategy) {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    $this->createTestUser(['email' => 'customer@example.com']);
    $agent = $this->createAgent();
    $ticket = Ticket::factory()->create(['department_id' => null]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'assign_agent',
        'value' => ['strategy' => $strategy],
    ]);

    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
})->with(['least_busy', 'round_robin']);

it('skips agents who cannot see a ticket with no department', function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    config(['escalated.accounts.scope_agents' => true]);
    $this->createAgent();
    $ticket = Ticket::factory()->create(['department_id' => null]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, [
        'type' => 'assign_agent',
        'value' => ['strategy' => 'least_busy'],
    ]);

    expect($ticket->fresh()->assigned_to)->toBeNull();
});

it('notifies the assignee and the staff following the ticket for send_notification', function () {
    Notification::fake();
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    $assignee = $this->createAgent();
    $follower = $this->createAgent(['email' => 'follower@example.com']);
    $customer = $this->createTestUser(['email' => 'customer@example.com']);
    $ticket = Ticket::factory()->create(['assigned_to' => $assignee->id]);
    $ticket->follow($follower->id);
    $ticket->follow($customer->id);

    $this->engine->executeAction(engineTestWorkflow(['name' => 'VIP watch']), $ticket, [
        'type' => 'send_notification',
        'value' => 'Call the customer about {{reference}}',
    ]);

    $sent = fn (WorkflowNotification $notification) => $notification->ticket->is($ticket)
        && $notification->workflowName === 'VIP watch'
        && $notification->body === "Call the customer about {$ticket->reference}";
    Notification::assertSentTo($assignee, WorkflowNotification::class, $sent);
    Notification::assertSentTo($follower, WorkflowNotification::class, $sent);
    Notification::assertNotSentTo($customer, WorkflowNotification::class);
});

it('mails the workflow notification with the ticket and the message', function () {
    $ticket = Ticket::factory()->create(['subject' => 'Printer on fire']);
    $notification = new WorkflowNotification($ticket, 'VIP watch', 'Call them back');

    $mail = $notification->toMail($this->createAgent());

    expect($notification->via($this->createAgent(['email' => 'other@example.com'])))->toBe(['mail'])
        ->and($mail->subject)->toContain($ticket->reference)->toContain('Printer on fire')
        ->and($mail->introLines)->toContain('Call them back')
        ->and($mail->actionUrl)->toContain($ticket->reference);
});

it('connects a send_webhook request to the address it checked', function () {
    $options = null;
    Http::fake(function ($request, $sent) use (&$options) {
        $options = $sent;

        return Http::response('ok');
    });
    $engine = new class extends WorkflowEngine
    {
        protected function resolveHost(string $host): string
        {
            return '93.184.215.14';
        }
    };

    $engine->executeAction(engineTestWorkflow(), Ticket::factory()->create(), [
        'type' => 'send_webhook',
        'value' => 'https://hooks.example.com/escalated',
    ]);

    expect($options['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hooks.example.com:443:93.184.215.14']);
});

it('sends a webhook to a host name only when the connection can be pinned', function (string $url, bool $sent) {
    Http::fake();
    Log::spy();
    app()->instance(OutboundUrlGuard::class, new class extends OutboundUrlGuard
    {
        protected function canPin(): bool
        {
            return false;
        }
    });
    $engine = new class extends WorkflowEngine
    {
        protected function resolveHost(string $host): string
        {
            return '93.184.215.14';
        }
    };

    $engine->executeAction(engineTestWorkflow(), Ticket::factory()->create(), ['type' => 'send_webhook', 'value' => $url]);

    if ($sent) {
        Http::assertSentCount(1);
    } else {
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($context['error'] ?? '', 'curl extension'))->once();
    }
})->with([['https://hooks.example.com/escalated', false], ['https://93.184.215.14/escalated', true]]);

// --- Requester and department condition fields ---

function ticketRequestedBy(TestUser $requester, array $attributes = []): Ticket
{
    return Ticket::factory()->create(array_merge([
        'requester_type' => $requester->getMorphClass(),
        'requester_id' => $requester->getKey(),
    ], $attributes));
}

it('resolves the listed requester and department fields', function () {
    $department = Department::create(['name' => 'Support Desk']);
    $requester = $this->createTestUser(['name' => 'Rita', 'email' => 'rita@example.com']);
    $ticket = ticketRequestedBy($requester, ['department_id' => $department->id]);

    expect($this->engine->resolveFieldValue('requester.id', $ticket))->toBe($requester->getKey())
        ->and($this->engine->resolveFieldValue('requester.name', $ticket))->toBe('Rita')
        ->and($this->engine->resolveFieldValue('requester.email', $ticket))->toBe('rita@example.com')
        ->and($this->engine->resolveFieldValue('department.id', $ticket))->toBe($department->id)
        ->and($this->engine->resolveFieldValue('department.slug', $ticket))->toBe('support-desk');
});

it('resolves only listed requester and department fields', function () {
    $department = Department::create(['name' => 'Support Desk']);
    $ticket = ticketRequestedBy($this->createTestUser(), ['department_id' => $department->id]);

    expect($this->engine->resolveFieldValue('requester.password', $ticket))->toBeNull()
        ->and($this->engine->resolveFieldValue('requester.created_at', $ticket))->toBeNull()
        ->and($this->engine->resolveFieldValue('department.agents', $ticket))->toBeNull();
});

it('leaves an unlisted requester field out of a dry run', function () {
    $ticket = ticketRequestedBy($this->createTestUser());
    $workflow = engineTestWorkflow(['conditions' => ['all' => [
        ['field' => 'requester.password', 'operator' => 'is_not_empty'],
    ]]]);

    $result = $this->engine->dryRun($workflow, $ticket);

    expect($result['conditions_matched'])->toBeFalse()
        ->and($result['condition_details'][0]['actual'])->toBeNull();
});

it('resolves requester fields the host adds, except hidden attributes', function () {
    config(['escalated.workflows.condition_fields.requester' => ['email', 'is_agent', 'password']]);
    $requester = $this->createAgent();
    $ticket = ticketRequestedBy($requester);
    $ticket->setRelation('requester', $requester->makeHidden('password'));

    expect($this->engine->resolveFieldValue('requester.is_agent', $ticket))->toBeTrue()
        ->and($this->engine->resolveFieldValue('requester.password', $ticket))->toBeNull();
});

it('applies the listed requester fields to guest tickets', function () {
    $ticket = Ticket::factory()->create(['requester_type' => null, 'requester_id' => null, 'guest_name' => 'Gina', 'guest_email' => 'gina@example.com']);

    expect($this->engine->resolveFieldValue('requester.email', $ticket))->toBe('gina@example.com')
        ->and($this->engine->resolveFieldValue('requester.name', $ticket))->toBe('Gina');

    config(['escalated.workflows.condition_fields.requester' => ['name']]);
    expect($this->engine->resolveFieldValue('requester.email', $ticket))->toBeNull()
        ->and($this->engine->resolveFieldValue('requester.name', $ticket))->toBe('Gina');
});

it('assigns after the department change when a workflow applies a macro', function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    config(['escalated.visibility' => 'department']);
    [$from, $to] = Department::factory()->count(2)->create();
    $agent = $this->createAgent();
    $to->agents()->attach($agent->id);
    $ticket = Ticket::factory()->create(['department_id' => $from->id, 'assigned_to' => null]);
    $macro = Macro::create(['name' => 'Hand over', 'actions' => [
        ['type' => 'assign', 'value' => $agent->id],
        ['type' => 'department', 'value' => $to->id],
    ], 'is_shared' => true]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, ['type' => 'apply_macro', 'value' => $macro->id]);

    expect($ticket->fresh()->only(['department_id', 'assigned_to']))->toBe(['department_id' => $to->id, 'assigned_to' => $agent->id]);
});

it('adds the tags of a macro that a workflow applies, stored by id or by name', function () {
    $byId = Tag::factory()->create();
    $named = collect(['Billing', 'Billing', '2025', '99999999999999999999'])->map(fn ($name, $i) => Tag::factory()->create(['name' => $name, 'slug' => "named-{$i}"]));
    Tag::factory()->create(['name' => (string) $byId->id]);
    $ticket = Ticket::factory()->create();
    $macro = Macro::create(['name' => 'Tag it', 'actions' => [
        ['type' => 'tags', 'value' => [(string) $byId->id, 'Billing', '2025', '99999999999999999999']],
    ], 'is_shared' => true]);

    $this->engine->executeAction(engineTestWorkflow(), $ticket, ['type' => 'apply_macro', 'value' => $macro->id]);

    expect($ticket->tags()->pluck(Tag::make()->getTable().'.id')->sort()->values()->all())
        ->toBe($named->pluck('id')->push($byId->id)->sort()->values()->all());
});

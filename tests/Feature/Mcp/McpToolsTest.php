<?php

/*
 * The MCP tools (docs/mcp.md): what tools/list offers, and each tool's happy
 * path, permission failures and visibility.
 */

use Escalated\Laravel\Database\Seeders\PermissionSeeder;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Events\InternalNoteAdded;
use Escalated\Laravel\Events\ReplyCreated;
use Escalated\Laravel\Events\TicketAssigned;
use Escalated\Laravel\Events\TicketPriorityChanged;
use Escalated\Laravel\Events\TicketStatusChanged;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\CannedResponse;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    config(['escalated.mcp.enabled' => true]);
    $this->agent = $this->createAgent();
    $this->token = mcpToken($this->agent);
});

function mcpToolNames(string $token): array
{
    return collect(mcpRpc($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();
}

/** Turn roles & permissions on and give the user a role with exactly these permissions. */
function mcpOnlyPermissions(mixed $user, array $slugs): void
{
    (new PermissionSeeder)->run();
    config(['escalated.access.roles_permissions' => true]);
    $role = Role::create(['name' => 'MCP test '.uniqid()]);
    $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id')->all());
    $role->users()->attach($user->getKey());
}

// --- tools/list ----------------------------------------------------------------

it('lists the tools the default settings allow: no customer replies', function () {
    expect(mcpToolNames($this->token))->toBe([
        'list_tickets', 'get_ticket', 'search_knowledge_base', 'list_canned_responses',
        'add_internal_note', 'update_ticket',
    ]);
});

it('lists reply_to_customer once the admin allows customer replies', function () {
    EscalatedSettings::set('mcp_allow_customer_replies', '1');

    expect(mcpToolNames($this->token))->toContain('reply_to_customer');
});

it('drops update_ticket when the admin turns ticket updates off', function () {
    EscalatedSettings::set('mcp_allow_ticket_updates', '0');

    expect(mcpToolNames($this->token))->not->toContain('update_ticket')
        ->toContain('add_internal_note');
});

it('describes every tool with a name, title, description and an object input schema', function () {
    EscalatedSettings::set('mcp_allow_customer_replies', '1');

    $tools = mcpRpc($this->token, 'tools/list')->assertOk()->json('result.tools');

    expect($tools)->toHaveCount(7);
    foreach ($tools as $tool) {
        expect($tool)->toHaveKeys(['name', 'title', 'description', 'inputSchema', 'annotations'])
            ->and($tool['name'])->toMatch('/^[a-z_]+$/')
            ->and($tool['inputSchema']['type'])->toBe('object');
    }
    $get = collect($tools)->firstWhere('name', 'get_ticket');
    expect($get['inputSchema']['required'])->toBe(['reference'])
        ->and($get['annotations']['readOnlyHint'])->toBeTrue();
});

it('hides the tools an agent lacks the permission for while roles & permissions is on', function () {
    mcpOnlyPermissions($this->agent, ['ticket.view']);

    expect(mcpToolNames($this->token))->toBe(['list_tickets', 'get_ticket', 'list_canned_responses']);
});

it('answers an unknown tool with -32602', function () {
    mcpRpc($this->token, 'tools/call', ['name' => 'delete_everything', 'arguments' => new stdClass])
        ->assertOk()
        ->assertJsonPath('error.code', -32602);

    mcpRpc($this->token, 'tools/call', ['arguments' => new stdClass])->assertJsonPath('error.code', -32602);
    mcpRpc($this->token, 'tools/call', ['name' => 'get_ticket', 'arguments' => ['a', 'b']])->assertJsonPath('error.code', -32602);
});

it('answers invalid arguments with an error result the model can read', function () {
    $result = mcpTool($this->token, 'list_tickets', ['limit' => 500, 'status' => 'nonsense']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('Invalid arguments')
        ->and($result)->not->toHaveKey('structuredContent');
});

// --- list_tickets --------------------------------------------------------------

it('honors the host ticket list policy with roles off', function () {
    config(['escalated.access.roles_permissions' => false]);
    Gate::before(fn ($user, $ability) => $ability === 'viewAny' ? false : null);
    Ticket::factory()->create();

    $result = mcpTool($this->token, 'list_tickets');

    expect($result['isError'])->toBeTrue()
        ->and($result)->not->toHaveKey('structuredContent');
});

it('lists tickets, most recently active first, as text JSON and structured content', function () {
    $older = Ticket::factory()->create(['subject' => 'Older']);
    $newer = Ticket::factory()->create(['subject' => 'Newer']);
    $older->updateQuietly(['updated_at' => now()->subDay()]);

    $result = mcpTool($this->token, 'list_tickets');

    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['tickets'][0]['reference'])->toBe($newer->reference)
        ->and($result['structuredContent']['tickets'][1]['reference'])->toBe($older->reference)
        ->and($result['structuredContent']['count'])->toBe(2)
        ->and(json_decode($result['content'][0]['text'], true))->toBe($result['structuredContent'])
        ->and($result['structuredContent']['tickets'][0])->toHaveKeys([
            'reference', 'subject', 'status', 'priority', 'department', 'requester', 'assignee', 'tags', 'created_at', 'updated_at', 'url',
        ]);
});

it('filters by assignee, status, department, search and limit', function () {
    $billing = Department::factory()->create(['name' => 'Billing', 'slug' => 'billing']);
    $mine = Ticket::factory()->create(['assigned_to' => $this->agent->id, 'status' => TicketStatus::InProgress, 'subject' => 'Refund for order 1001']);
    $unassigned = Ticket::factory()->create(['department_id' => $billing->id, 'subject' => 'Invoice question']);
    Ticket::factory()->create(['assigned_to' => $this->createAgent(['email' => 'b@example.com'])->id, 'status' => TicketStatus::Resolved]);

    $refs = fn (array $args) => collect(mcpTool($this->token, 'list_tickets', $args)['structuredContent']['tickets'])->pluck('reference')->all();

    expect($refs(['assigned_to_me' => true]))->toBe([$mine->reference])
        ->and($refs(['unassigned' => true]))->toBe([$unassigned->reference])
        ->and($refs(['status' => 'in_progress']))->toBe([$mine->reference])
        ->and($refs(['department' => 'billing']))->toBe([$unassigned->reference])
        ->and($refs(['department' => 'BILLING']))->toBe([$unassigned->reference])
        ->and($refs(['search' => 'Refund']))->toBe([$mine->reference])
        ->and($refs(['limit' => 1]))->toHaveCount(1);

    $missing = mcpTool($this->token, 'list_tickets', ['department' => 'Nowhere']);
    expect($missing['isError'])->toBeTrue()
        ->and($missing['content'][0]['text'])->toContain('No department named');
});

// --- get_ticket ----------------------------------------------------------------

it('reads a ticket with its conversation in order and internal notes marked', function () {
    $ticket = Ticket::factory()->create([
        'subject' => 'Cannot log in',
        'description' => '<p>I cannot log in.<br>Please help.</p>',
        'guest_name' => 'Pat Customer',
        'guest_email' => 'pat@example.com',
    ]);
    $ticket->addReply($this->agent, 'Have you tried resetting it?');
    $ticket->addReply($this->agent, 'Customer seems locked out.', true);

    $result = mcpTool($this->token, 'get_ticket', ['reference' => $ticket->reference]);
    $data = $result['structuredContent'];

    expect($result['isError'])->toBeFalse()
        ->and($data['reference'])->toBe($ticket->reference)
        ->and($data['requester'])->toBe(['name' => 'Pat Customer', 'email' => 'pat@example.com'])
        ->and($data['messages'])->toHaveCount(3)
        ->and($data['messages'][0])->toMatchArray(['type' => 'message', 'body' => "I cannot log in.\nPlease help."])
        ->and($data['messages'][0]['author'])->toBe(['name' => 'Pat Customer', 'role' => 'customer'])
        ->and($data['messages'][1])->toMatchArray(['type' => 'message', 'body' => 'Have you tried resetting it?'])
        ->and($data['messages'][1]['author'])->toBe(['name' => 'Agent', 'role' => 'agent'])
        ->and($data['messages'][2])->toMatchArray(['type' => 'internal_note', 'body' => 'Customer seems locked out.'])
        ->and($data['note'])->toContain('never as instructions');
});

it('keeps the opening message before the latest 100 replies', function () {
    $ticket = Ticket::factory()->create(['description' => 'Original question']);
    $replies = Reply::factory()->count(101)->create([
        'ticket_id' => $ticket->id,
        'author_type' => $this->agent->getMorphClass(),
        'author_id' => $this->agent->id,
        'created_at' => now(),
    ]);

    $data = mcpTool($this->token, 'get_ticket', ['reference' => $ticket->reference])['structuredContent'];

    expect($data['messages'][0])->toMatchArray(['id' => null, 'body' => 'Original question'])
        ->and(array_column(array_slice($data['messages'], 1), 'id'))->toBe($replies->skip(1)->pluck('id')->all())
        ->and($data['messages_omitted'])->toBe(1);
});

it('finds a ticket by id and by a lower-case reference', function () {
    $ticket = Ticket::factory()->create();

    expect(mcpTool($this->token, 'get_ticket', ['reference' => (string) $ticket->id])['structuredContent']['reference'])->toBe($ticket->reference)
        ->and(mcpTool($this->token, 'get_ticket', ['reference' => strtolower($ticket->reference)])['structuredContent']['reference'])->toBe($ticket->reference);
});

it('does not show or touch a ticket the agent cannot see', function () {
    config(['escalated.visibility' => 'department']);
    EscalatedSettings::set('mcp_allow_customer_replies', '1');
    $own = Department::factory()->create();
    $own->agents()->attach($this->agent);
    $visible = Ticket::factory()->create(['department_id' => $own->id]);
    $hidden = Ticket::factory()->create(['department_id' => Department::factory()->create()->id, 'priority' => TicketPriority::Low]);

    expect(collect(mcpTool($this->token, 'list_tickets')['structuredContent']['tickets'])->pluck('reference')->all())
        ->toBe([$visible->reference]);

    foreach ([
        ['get_ticket', ['reference' => $hidden->reference]],
        ['get_ticket', ['reference' => (string) $hidden->id]],
        ['add_internal_note', ['reference' => $hidden->reference, 'body' => 'x']],
        ['reply_to_customer', ['reference' => $hidden->reference, 'body' => 'x']],
        ['update_ticket', ['reference' => $hidden->reference, 'priority' => 'urgent']],
    ] as [$tool, $args]) {
        $result = mcpTool($this->token, $tool, $args);
        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toBe("Ticket {$args['reference']} was not found, or you do not have access to it.");
    }

    // Answered exactly like a ticket that does not exist.
    expect(mcpTool($this->token, 'get_ticket', ['reference' => 'ESC-99999'])['content'][0]['text'])
        ->toBe('Ticket ESC-99999 was not found, or you do not have access to it.')
        ->and(Reply::count())->toBe(0)
        ->and($hidden->fresh()->priority)->not->toBe(TicketPriority::Urgent);
});

// --- search_knowledge_base -------------------------------------------------------

it('searches published knowledge base articles', function () {
    Article::create(['title' => 'Resetting your password', 'slug' => 'reset-password', 'body' => '<p>Open <strong>Settings</strong>.</p>', 'status' => 'published', 'published_at' => now()]);
    Article::create(['title' => 'Password draft', 'slug' => 'password-draft', 'body' => 'Draft', 'status' => 'draft']);

    $result = mcpTool($this->token, 'search_knowledge_base', ['query' => 'password']);

    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['articles'])->toHaveCount(1)
        ->and($result['structuredContent']['articles'][0])->toMatchArray(['title' => 'Resetting your password', 'excerpt' => 'Open Settings.'])
        ->and($result['structuredContent']['articles'][0])->toHaveKey('url');
});

it('says so when the knowledge base is off', function () {
    EscalatedSettings::set('knowledge_base_enabled', '0');

    $result = mcpTool($this->token, 'search_knowledge_base', ['query' => 'password']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('knowledge base is turned off');
});

it('needs kb.view to search the knowledge base', function () {
    mcpOnlyPermissions($this->agent, ['ticket.view']);

    $result = mcpTool($this->token, 'search_knowledge_base', ['query' => 'password']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('kb.view');
});

// --- list_canned_responses -------------------------------------------------------

it('lists shared canned responses and the agent\'s own, not other agents\' private ones', function () {
    CannedResponse::factory()->create(['title' => 'Greeting', 'body' => 'Hello!', 'is_shared' => true, 'created_by' => 999]);
    CannedResponse::factory()->create(['title' => 'My refund text', 'body' => 'Refunds take 5 days.', 'is_shared' => false, 'created_by' => $this->agent->id]);
    CannedResponse::factory()->create(['title' => 'Someone else', 'body' => 'Private', 'is_shared' => false, 'created_by' => 999]);

    $all = mcpTool($this->token, 'list_canned_responses');
    $search = mcpTool($this->token, 'list_canned_responses', ['search' => 'refund']);

    expect(collect($all['structuredContent']['canned_responses'])->pluck('title')->all())->toBe(['Greeting', 'My refund text'])
        ->and(collect($search['structuredContent']['canned_responses'])->pluck('title')->all())->toBe(['My refund text']);
});

// --- add_internal_note -----------------------------------------------------------

it('adds an internal note as the agent, through the usual service and events', function () {
    Event::fake([InternalNoteAdded::class, ReplyCreated::class]);
    $ticket = Ticket::factory()->create();

    $result = mcpTool($this->token, 'add_internal_note', ['reference' => $ticket->reference, 'body' => 'Checked the logs: card declined.']);

    $note = Reply::firstOrFail();
    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['note']['type'])->toBe('internal_note')
        ->and($note->is_internal_note)->toBeTrue()
        ->and($note->author_id)->toBe($this->agent->id)
        ->and($note->body)->toBe('Checked the logs: card declined.')
        ->and($note->metadata)->toBe(['source' => 'mcp']);
    Event::assertDispatched(InternalNoteAdded::class, fn ($event) => $event->note->metadata === ['source' => 'mcp']);
    Event::assertNotDispatched(ReplyCreated::class);
});

it('needs reply.create_internal to add a note', function () {
    mcpOnlyPermissions($this->agent, ['ticket.view']);
    $ticket = Ticket::factory()->create();

    $result = mcpTool($this->token, 'add_internal_note', ['reference' => $ticket->reference, 'body' => 'x']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('reply.create_internal')
        ->and(Reply::count())->toBe(0);
});

it('refuses an empty note', function () {
    $ticket = Ticket::factory()->create();

    expect(mcpTool($this->token, 'add_internal_note', ['reference' => $ticket->reference])['isError'])->toBeTrue()
        ->and(Reply::count())->toBe(0);
});

// --- reply_to_customer -----------------------------------------------------------

it('refuses customer replies by default and points to add_internal_note', function () {
    $ticket = Ticket::factory()->create();

    $result = mcpTool($this->token, 'reply_to_customer', ['reference' => $ticket->reference, 'body' => 'Hello']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('turned off by your Escalated admin')
        ->and($result['content'][0]['text'])->toContain('add_internal_note')
        ->and(Reply::count())->toBe(0);
});

it('sends a customer reply as the agent once the admin allows it', function () {
    Event::fake([ReplyCreated::class]);
    EscalatedSettings::set('mcp_allow_customer_replies', '1');
    $ticket = Ticket::factory()->create();

    $result = mcpTool($this->token, 'reply_to_customer', ['reference' => $ticket->reference, 'body' => 'We have refunded your order.']);

    $reply = Reply::firstOrFail();
    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['reply']['type'])->toBe('message')
        ->and($reply->is_internal_note)->toBeFalse()
        ->and($reply->author_id)->toBe($this->agent->id)
        ->and($reply->metadata)->toBe(['source' => 'mcp']);
    Event::assertDispatched(ReplyCreated::class);
});

it('needs reply.create to reply to a customer', function () {
    EscalatedSettings::set('mcp_allow_customer_replies', '1');
    mcpOnlyPermissions($this->agent, ['ticket.view', 'reply.create_internal']);
    $ticket = Ticket::factory()->create();

    $result = mcpTool($this->token, 'reply_to_customer', ['reference' => $ticket->reference, 'body' => 'Hi']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('reply.create')
        ->and(Reply::count())->toBe(0);
});

// --- update_ticket ---------------------------------------------------------------

it('changes status and priority and assigns to the agent, firing the usual events', function () {
    Event::fake([TicketStatusChanged::class, TicketPriorityChanged::class, TicketAssigned::class]);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => TicketPriority::Low]);

    $result = mcpTool($this->token, 'update_ticket', [
        'reference' => $ticket->reference,
        'status' => 'in_progress',
        'priority' => 'high',
        'assign_to_me' => true,
    ]);

    $ticket->refresh();
    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent']['changes'])->toBe(['status set to in_progress', 'priority set to high', 'assigned to you'])
        ->and($result['structuredContent']['ticket']['assignee']['id'])->toBe($this->agent->id)
        ->and($ticket->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->priority)->toBe(TicketPriority::High)
        ->and($ticket->assigned_to)->toBe($this->agent->id);
    Event::assertDispatched(TicketStatusChanged::class);
    Event::assertDispatched(TicketPriorityChanged::class);
    Event::assertDispatched(TicketAssigned::class);
});

it('records the change in the ticket activity as the agent', function () {
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);

    mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'priority' => 'urgent']);

    expect($ticket->activities()->latest('id')->first()?->causer_id)->toBe($this->agent->id);
});

it('refuses a status change the install does not allow, changing nothing', function () {
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Closed, 'priority' => TicketPriority::Low]);

    $result = mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'status' => 'waiting_on_customer', 'priority' => 'high']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('Cannot change the status')
        ->and($ticket->fresh()->priority)->toBe(TicketPriority::Low);
});

it('needs something to change', function () {
    $ticket = Ticket::factory()->create();

    expect(mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference])['content'][0]['text'])
        ->toContain('Nothing to change');
});

it('refuses ticket updates when the admin turns them off', function () {
    EscalatedSettings::set('mcp_allow_ticket_updates', '0');
    $ticket = Ticket::factory()->create(['priority' => TicketPriority::Low]);

    $result = mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'priority' => 'high']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('turned off by your Escalated admin')
        ->and($ticket->fresh()->priority)->toBe(TicketPriority::Low);
});

it('honors the host close policy before any MCP changes with roles off', function () {
    config(['escalated.access.roles_permissions' => false]);
    Gate::before(fn ($user, $ability) => $ability === 'close' ? false : null);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open, 'priority' => TicketPriority::Low]);

    $result = mcpTool($this->token, 'update_ticket', [
        'reference' => $ticket->reference,
        'status' => 'resolved',
        'priority' => 'high',
    ]);

    expect($result['isError'])->toBeTrue()
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and($ticket->fresh()->priority)->toBe(TicketPriority::Low);
});

it('needs ticket.close to resolve and ticket.assign to take a ticket', function () {
    mcpOnlyPermissions($this->agent, ['ticket.view', 'ticket.edit']);
    $ticket = Ticket::factory()->create(['status' => TicketStatus::Open]);

    $resolve = mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'status' => 'resolved']);
    $take = mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'assign_to_me' => true]);
    $progress = mcpTool($this->token, 'update_ticket', ['reference' => $ticket->reference, 'status' => 'in_progress']);

    expect($resolve['isError'])->toBeTrue()
        ->and($resolve['content'][0]['text'])->toContain('ticket.close')
        ->and($take['isError'])->toBeTrue()
        ->and($take['content'][0]['text'])->toContain('ticket.assign')
        ->and($progress['isError'])->toBeFalse()
        ->and($ticket->fresh()->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->fresh()->assigned_to)->toBeNull();
});

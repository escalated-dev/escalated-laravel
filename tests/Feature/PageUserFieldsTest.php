<?php

use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\SideConversation;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Escalated\Laravel\Support\PageUsers;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Schema::table('users', fn ($table) => $table->string('billing_reference')->nullable());

    $this->customer = $this->createTestUser(['email' => 'customer@example.com', 'billing_reference' => 'cus_private']);
    $this->admin = $this->createAdmin(['billing_reference' => 'cus_private']);
    $this->ticket = Ticket::factory()->create([
        'requester_type' => $this->customer->getMorphClass(), 'requester_id' => $this->customer->id, 'assigned_to' => $this->admin->id,
    ]);
    $this->ticket->addReply($this->customer, 'Hello');
});

it('sends only the user fields the screens show', function (string $route) {
    $linked = Ticket::factory()->create();
    $linked->addReply($this->customer, 'Hello');
    TicketLink::create(['parent_ticket_id' => $this->ticket->id, 'child_ticket_id' => $linked->id, 'link_type' => 'related']);

    $response = $this->actingAs($this->admin)->withHeaders(['X-Inertia' => 'true'])->get(route($route, $this->ticket->reference))->assertOk();

    expect($response->getContent())->not->toContain('cus_private')->not->toContain('"email_verified_at"');
    $response->assertJsonPath('props.ticket.requester', ['id' => $this->customer->id, 'name' => 'Test User', 'email' => 'customer@example.com'])
        ->assertJsonPath('props.ticket.assignee.name', 'Admin')
        ->assertJsonPath('props.ticket.replies.0.author.name', 'Test User')
        ->assertJsonPath('props.ticket.related_tickets', [['id' => $linked->id, 'reference' => $linked->reference, 'subject' => $linked->subject, 'status' => 'open']]);
})->with(['escalated.agent.tickets.show', 'escalated.admin.tickets.show']);

it('limits users in ticket lists and in the panel\'s JSON', function () {
    $conversation = SideConversation::create(['ticket_id' => $this->ticket->id, 'subject' => 'S', 'channel' => 'internal', 'created_by' => $this->admin->id]);
    $conversation->replies()->create(['body' => 'B', 'author_id' => $this->admin->id]);
    ChatSession::create(['ticket_id' => $this->ticket->id, 'customer_session_id' => 'c1', 'agent_id' => $this->admin->id, 'status' => 'active', 'started_at' => now()]);
    ChatSession::create(['ticket_id' => $this->ticket->id, 'customer_session_id' => 'c2', 'status' => 'waiting', 'started_at' => now()]);
    $this->actingAs($this->admin);

    $list = $this->withHeaders(['X-Inertia' => 'true'])->get(route('escalated.agent.tickets.index'))->assertOk();
    $conversations = $this->getJson(route('escalated.admin.tickets.side-conversations.index', $this->ticket->reference))->assertOk()
        ->assertJsonPath('conversations.0.creator.name', 'Admin');
    $chats = $this->getJson(route('escalated.admin.chat.active'))->assertOk()->assertJsonPath('sessions.0.agent.name', 'Admin');
    $queue = $this->getJson(route('escalated.admin.chat.queue'))->assertOk()->assertJsonPath('sessions.0.ticket.requester.name', 'Test User');

    foreach ([$list, $conversations, $chats, $queue] as $response) {
        expect($response->getContent())->not->toContain('cus_private');
    }
});

it('sends the fields the host adds, and leaves the models it was given alone', function () {
    config(['escalated.page_user_fields' => ['billing_reference']]);
    $ticket = $this->ticket->load('requester');

    $page = PageUsers::limit(['tickets' => new LengthAwarePaginator(collect([$ticket]), 1, 10), 'n' => 1]);

    expect($page['tickets']->toArray()['data'][0]['requester'])->toBe(['id' => $this->customer->id, 'name' => 'Test User', 'billing_reference' => 'cus_private'])
        ->and($page['n'])->toBe(1)
        ->and($ticket->toArray()['requester'])->toHaveKey('email');
});

it('sends no field the host\'s model leaves out itself', function (array $visible, array $sent) {
    $user = $this->customer->setVisible($visible);

    expect(PageUsers::limit($user)->toArray())->toBe($sent);
})->with([
    [['name', 'billing_reference'], ['name' => 'Test User']],
    [['billing_reference'], []],
]);

it('keeps the key of a requester with a key of its own', function () {
    $requester = new class(['customer_uuid' => 'c-1', 'name' => 'Customer', 'billing_reference' => 'cus_private']) extends TestUser
    {
        protected $primaryKey = 'customer_uuid';

        protected $keyType = 'string';

        public $incrementing = false;
    };

    expect(PageUsers::limit($requester)->toArray())->toBe(['customer_uuid' => 'c-1', 'name' => 'Customer']);
});

it('gives every ticket its own users when they are loaded on the way', function () {
    // PHP gives the ID of a freed object to a new one. Enough tickets of
    // different kinds for that to happen.
    mt_srand(3);
    $users = collect(range(1, 20))->map(fn (int $n) => TestUser::create(['name' => "Customer {$n}", 'email' => "customer{$n}@example.com", 'password' => 'x']));
    foreach (range(1, 120) as $n) {
        $user = $users[mt_rand(0, 19)];
        $ticket = Ticket::factory()->create(mt_rand(0, 3) > 0
            ? ['requester_type' => $user->getMorphClass(), 'requester_id' => $user->id]
            : ['requester_type' => null, 'requester_id' => null, 'guest_name' => 'Guest', 'guest_token' => "token-{$n}"]);
        if (mt_rand(0, 1) === 1) {
            $ticket->addReply($users[mt_rand(0, 19)], 'Hello');
        }
    }
    $names = fn ($tickets) => $tickets->map(fn (Ticket $ticket) => [$ticket->id, $ticket->requester_name, $ticket->last_reply_author])->all();

    foreach (range(1, 5) as $ignored) {
        expect($names(PageUsers::limit(Ticket::all())))->toBe($names(Ticket::all()));
    }
});

it('sends the name of the requester\'s organization, never the record', function (Closure $prepare, ?string $expected) {
    $requester = $prepare($this->customer);
    $page = PageUsers::limit(['ticket' => $this->ticket->setRelation('requester', $requester)])['ticket']->toArray();

    expect($page['organization'] ?? null)->toBe($expected)
        ->and($page['requester'])->not->toHaveKeys(['organization', 'company'])
        ->and(json_encode($page))->not->toContain('cus_private');
})->with(function () {
    $record = fn () => (new TestUser)->forceFill(['name' => 'Acme', 'billing_reference' => 'cus_private']);

    return [
        'a column' => [fn (TestUser $user) => $user->forceFill(['company' => 'Acme']), 'Acme'],
        'a loaded relation' => [fn (TestUser $user) => $user->setRelation('organization', $record()), 'Acme'],
        'the organization first' => [fn (TestUser $user) => $user->forceFill(['company' => 'Other'])->setRelation('organization', $record()), 'Acme'],
        'a hidden one' => [fn (TestUser $user) => $user->forceFill(['company' => 'Acme'])->makeHidden('company'), null],
        'not in the visible list' => [fn (TestUser $user) => $user->forceFill(['company' => 'Acme'])->setVisible(['id', 'name']), null],
        'a record that hides its name' => [fn (TestUser $user) => $user->setRelation('organization', $record()->makeHidden('name')), null],
        'a record that does not list its name' => [fn (TestUser $user) => $user->setRelation('organization', $record()->setVisible(['id'])), null],
        'none' => [fn (TestUser $user) => $user, null],
    ];
});

it('sends whether the requester is online when the host sets it', function () {
    expect(PageUsers::limit($this->customer->forceFill(['is_online' => true]))->toArray())->toHaveKey('is_online', true);
});

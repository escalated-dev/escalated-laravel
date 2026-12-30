<?php

/*
 * The same rule on every path: role permissions on email replies, shared
 * page data and broadcast channels, limits on the portal and token checks,
 * and what a plugin upload may contain.
 */

use Escalated\Laravel\EscalatedServiceProvider;
use Escalated\Laravel\Http\Controllers\Admin\TicketController;
use Escalated\Laravel\Http\Controllers\Concerns\GuardsNewsletterSending;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MessageIdUtil;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\InboundEmail;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Newsletter\NewsletterListMember;
use Escalated\Laravel\Models\Newsletter\NewsletterTemplate;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\ChatRoutingService;
use Escalated\Laravel\Services\InboundEmailService;
use Escalated\Laravel\Services\PluginService;
use Escalated\Laravel\Services\PluginUIService;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\AgentChats;
use Escalated\Laravel\Support\AssignableAgents;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Notification::fake();

    $this->withRole = function ($user, string ...$slugs) {
        config(['escalated.access.roles_permissions' => true]);
        $role = Role::create(['name' => 'Limited', 'slug' => 'limited-'.uniqid()]);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'test']));
        }
        $role->users()->attach($user->id);

        return $user;
    };
    $this->waitingChat = function () {
        $ticket = Ticket::factory()->create(['guest_name' => 'Sam', 'guest_email' => 'sam@customer.test', 'subject' => 'Refund']);

        return ChatSession::create(['ticket_id' => $ticket->id, 'customer_session_id' => 's-'.uniqid(), 'status' => 'waiting', 'started_at' => now()]);
    };
    $this->shared = function ($user) {
        $this->actingAs($user);

        return value(Inertia::getShared('escalated'));
    };
});

it('needs the role permission for a reply or note sent by email', function (string $body, array $permissions, bool $posted) {
    config([
        'escalated.email.inbound_secret' => 'test-secret',
        'escalated.email.domain' => 'support.example.com',
        'escalated.inbound_email.agent_replies.enabled' => true,
        'escalated.inbound_email.agent_replies.require_authentication' => false,
    ]);
    $agent = ($this->withRole)($this->createAgent(['email' => 'dana@example.com']), ...$permissions);
    $ticket = Ticket::factory()->create();

    $inbound = app(InboundEmailService::class)->process(new InboundMessage(
        fromEmail: 'dana@example.com', fromName: 'Dana',
        toEmail: MessageIdUtil::buildAgentReplyTo($ticket->id, $agent->getKey(), 'test-secret', 'support.example.com'),
        subject: 'RE: ticket', bodyText: $body, bodyHtml: null, messageId: '<'.uniqid().'@example.com>',
    ), 'postmark');

    expect(Reply::where('ticket_id', $ticket->id)->count())->toBe($posted ? 1 : 0)
        ->and($inbound)->toBeInstanceOf(InboundEmail::class);
})->with([
    'reply without it' => ['Ships Monday.', ['ticket.view', 'reply.create_internal'], false],
    'reply with it' => ['Ships Monday.', ['ticket.view', 'reply.create'], true],
    'note without it' => ["#note\nAsk Pat.", ['ticket.view', 'reply.create'], false],
    'note with it' => ["#note\nAsk Pat.", ['ticket.view', 'reply.create_internal'], true],
]);

it('keeps an opt-out when a list is imported in another letter case', function () {
    config(['escalated.enable_newsletters' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));
    $contact = Contact::findOrCreateByEmail('jane@example.com');
    $contact->update(['marketing_opt_out_at' => now()]);
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);

    $this->actingAs($this->createAdmin())->post("/admin/newsletters/lists/{$list->id}/import", [
        'file' => UploadedFile::fake()->createWithContent('list.csv', "Jane@Example.com\n"),
    ])->assertRedirect();

    expect(Contact::count())->toBe(1)
        ->and(NewsletterListMember::where('list_id', $list->id)->pluck('contact_id')->all())->toBe([$contact->id]);
});

it('finds an opted-out contact stored in mixed case', function () {
    config(['escalated.enable_newsletters' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));
    $stored = Contact::create(['email' => 'Jane@Example.com', 'marketing_opt_out_at' => now(), 'metadata' => []]);
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);

    $this->actingAs($this->createAdmin())->post("/admin/newsletters/lists/{$list->id}/import", [
        'file' => UploadedFile::fake()->createWithContent('list.csv', "Jane@Example.com\njane@example.com\n"),
    ])->assertRedirect();

    expect(Contact::pluck('id')->all())->toBe([$stored->id])
        ->and(NewsletterListMember::pluck('contact_id')->all())->toBe([$stored->id]);
});

it('does not list one address twice when contacts share it in other letter cases', function () {
    config(['escalated.enable_newsletters' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));
    Contact::create(['email' => 'Jane@Example.com', 'metadata' => []]);
    $listed = Contact::create(['email' => 'jane@example.com', 'metadata' => []]);
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    NewsletterListMember::create(['list_id' => $list->id, 'contact_id' => $listed->id]);

    $this->actingAs($this->createAdmin())->post("/admin/newsletters/lists/{$list->id}/import", [
        'file' => UploadedFile::fake()->createWithContent('list.csv', 'jane@example.com
'),
    ])->assertRedirect();

    expect(NewsletterListMember::pluck('contact_id')->all())->toBe([$listed->id]);

    // Once one of them opts out, only that one stays on the list.
    $optedOut = Contact::where('email', 'Jane@Example.com')->sole();
    $optedOut->update(['marketing_opt_out_at' => now()]);
    $this->post("/admin/newsletters/lists/{$list->id}/import", [
        'file' => UploadedFile::fake()->createWithContent('list.csv', "jane@example.com\n"),
    ])->assertRedirect();
    expect(NewsletterListMember::pluck('contact_id')->all())->toBe([$optedOut->id]);
})->skip(fn () => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB keep such addresses unique');

it('needs the send permission to change what a scheduled newsletter reads', function (array $permissions, int $status) {
    config(['escalated.enable_newsletters' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $template = NewsletterTemplate::create(['name' => 'T', 'theme' => 'default', 'body_markdown' => 'before']);
    Newsletter::create(['subject' => 'S', 'from_email' => 'f@example.com', 'target_list_id' => $list->id,
        'template_id' => $template->id, 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
    $contact = Contact::findOrCreateByEmail('jane@example.com');
    $user = ($this->withRole)($this->createAdmin(), ...$permissions);

    $this->actingAs($user)->put("/admin/newsletters/templates/{$template->id}", ['name' => 'T', 'theme' => 'default', 'body_markdown' => 'after'])->assertStatus($status);
    $this->actingAs($user)->post("/admin/newsletters/lists/{$list->id}/members", ['contact_id' => $contact->id])->assertStatus($status);

    expect($template->fresh()->body_markdown)->toBe($status === 302 ? 'after' : 'before')
        ->and(NewsletterListMember::count())->toBe($status === 302 ? 1 : 0);
})->with([
    'manage only' => [['newsletters.manage'], 403],
    'manage and send' => [['newsletters.manage', 'newsletters.send'], 302],
]);

it('shares live chats only with staff who may see tickets', function () {
    EscalatedSettings::set('chat_enabled', '1');
    ($this->waitingChat)();
    $agent = $this->createAgent();
    expect(($this->shared)($agent)['chat_queue'])->toHaveCount(1);

    ($this->withRole)($agent, 'kb.view');
    expect(($this->shared)($agent))->not->toHaveKeys(['chat_queue', 'active_chats']);

    ($this->withRole)($agent, 'ticket.view');
    expect(($this->shared)($agent)['chat_queue'])->toHaveCount(1);
});

it('leaves out chats the host policy keeps from the agent', function () {
    EscalatedSettings::set('chat_enabled', '1');
    ($this->waitingChat)();
    Gate::before(fn ($user, $ability) => $ability === 'view' ? false : null);

    expect(($this->shared)($this->createAgent())['chat_queue'])->toBe([]);
});

it('fills the chat queue past the chats the policy hides', function () {
    $agent = $this->createAgent();
    $sessions = [($this->waitingChat)(), ($this->waitingChat)(), ($this->waitingChat)()];
    foreach ($sessions as $i => $session) {
        $session->update(['started_at' => now()->subMinutes(10 - $i)]);
    }
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'view' && $arguments[0]->is($sessions[0]->ticket) ? false : null);

    expect(array_column(AgentChats::waiting($agent, 1), 'id'))->toBe([$sessions[1]->id])
        ->and(array_column(AgentChats::waiting($agent, 2), 'id'))->toBe([$sessions[1]->id, $sessions[2]->id]);

    // A shared start time neither repeats nor drops a chat between batches.
    ChatSession::query()->update(['started_at' => now()]);
    expect(array_column(AgentChats::waiting($agent, 2), 'id'))->toBe([$sessions[1]->id, $sessions[2]->id]);
});

it('gives chats and tickets only to staff who may see tickets', function () {
    $agent = $this->createAgent();
    AgentProfile::forUser($agent->id)->update(['chat_status' => 'online']);
    $ticket = Ticket::factory()->create();
    $found = fn () => app(ChatRoutingService::class)->findAvailableAgent(null, $ticket)?->getKey();

    ($this->withRole)($agent, 'kb.view');
    expect($found())->toBeNull()
        ->and(array_column(AssignableAgents::for($ticket), 'id'))->not->toContain($agent->id);
    // The admin picker asks the host's user model who is staff.
    $model = new class extends TestUser
    {
        public function escalated_agent(): bool
        {
            return (bool) $this->is_agent;
        }
    };
    config(['escalated.user_model' => $model::class]);
    $picker = new class extends TicketController
    {
        public function __construct() {}

        public function offered(Ticket $ticket): array
        {
            return array_column($this->getAgents($ticket), 'id');
        }
    };
    expect($picker->offered($ticket))->not->toContain($agent->id);

    ($this->withRole)($agent, 'ticket.view');
    expect($found())->toBe($agent->id)->and($picker->offered($ticket))->toContain($agent->id);
});

it('does not send live chats with the page that asks for the second factor', function () {
    EscalatedSettings::set('chat_enabled', '1');
    config(['escalated.access.two_factor' => true]);
    ($this->waitingChat)();
    $agent = $this->createAgent();
    TwoFactor::create(['user_id' => $agent->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'recovery_codes' => [], 'confirmed_at' => now()]);

    $page = $this->actingAs($agent)->get(route('escalated.two-factor.challenge'))->assertOk()->original->getData()['page'];

    expect($page['props']['escalated'])->not->toHaveKeys(['chat_queue', 'active_chats']);
});

it('keeps staff without ticket.view off the ticket and chat channels', function () {
    require __DIR__.'/../../routes/channels.php';
    $channel = fn (string $name) => Broadcast::driver()->getChannels()[$name];
    $session = ($this->waitingChat)();
    $agent = $this->createAgent();
    $assigned = ChatSession::create(['ticket_id' => Ticket::factory()->create()->id, 'customer_session_id' => 'a-'.uniqid(), 'status' => 'active', 'agent_id' => $agent->id, 'started_at' => now()]);
    $own = Ticket::factory()->create(['requester_type' => $agent->getMorphClass(), 'requester_id' => $agent->id]);
    $joins = fn () => [
        (bool) $channel('escalated.tickets')($agent),
        (bool) $channel('escalated.tickets.{ticketId}')($agent, (string) $session->ticket_id),
        (bool) $channel('escalated.chat.queue')($agent),
        (bool) $channel('escalated.chat.{sessionId}')($agent, (string) $session->id),
        (bool) $channel('escalated.chat.{sessionId}')($agent, (string) $assigned->id),
        (bool) $channel('escalated.tickets.{ticketId}')($agent, (string) $own->id),
    ];

    expect($joins())->toBe([true, true, true, true, true, true]);
    ($this->withRole)($agent, 'kb.view');
    expect($joins())->toBe([false, false, false, false, false, true]);
    // Their own ticket, but not as an agent present on it.
    request()->merge(['channel_name' => 'presence-escalated.tickets.'.$own->id]);
    expect($channel('escalated.tickets.{ticketId}')($agent, (string) $own->id))->toBeFalse();
    request()->merge(['channel_name' => '']);
    ($this->withRole)($agent, 'ticket.view');
    expect($joins())->toBe([true, true, true, true, true, true]);
});

it('does not split an internal note into a ticket the customer reads', function () {
    $ticket = Ticket::factory()->create();
    $note = Reply::create(['ticket_id' => $ticket->id, 'body' => 'Internal', 'is_internal_note' => true, 'is_pinned' => false]);

    expect(fn () => app(TicketService::class)->splitTicket($ticket, $note))->toThrow(HttpException::class)
        ->and(Ticket::count())->toBe(1);
});

it('asks the ticket policy for admin chat actions', function () {
    $session = ($this->waitingChat)();
    Gate::before(fn ($user, $ability) => in_array($ability, ['view', 'reply'], true) ? false : null);
    $this->actingAs($this->createAdmin());

    $this->postJson(route('escalated.admin.chat.accept', $session))->assertForbidden();
    $this->postJson(route('escalated.admin.chat.end', $session))->assertForbidden();
    $this->getJson(route('escalated.admin.chat.queue'))->assertOk()->assertJsonCount(0, 'sessions');
    expect($session->fresh()->status->value)->toBe('waiting');
});

it('sends plugin items meant for agents to staff only', function () {
    $ui = app(PluginUIService::class);
    $ui->addMenuItem(['label' => 'For agents', 'section' => 'agent', 'url' => '/a']);
    $ui->addMenuItem(['label' => 'For everyone', 'section' => 'customer', 'url' => '/b']);
    $ui->addDashboardWidget(['id' => 'w', 'label' => 'Agent widget', 'component' => 'W']);

    $customer = $ui->sharedExtensions($this->createTestUser());
    expect(json_encode($customer))->toContain('For everyone')->not->toContain('For agents')->not->toContain('Agent widget')
        ->and(json_encode($ui->sharedExtensions(null)))->not->toContain('For agents')->not->toContain('Agent widget')
        ->and(json_encode($ui->sharedExtensions($this->createAgent())))->toContain('For agents')->toContain('Agent widget');
});

it('limits new tickets from one customer, not from the next', function () {
    config(['escalated.customer_rate_limits.tickets_per_minute' => 2]);
    $post = fn ($user) => $this->actingAs($user)->post(route('escalated.customer.tickets.store'), ['subject' => 'Help', 'description' => 'Please']);
    $first = $this->createTestUser(['email' => 'one@example.com']);

    $post($first)->assertRedirect();
    $post($first)->assertRedirect();
    $post($first)->assertStatus(429);
    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => '']);
    expect($post($first)->assertStatus(429)->headers->get('Retry-After'))->toBeNumeric();
    $this->flushHeaders();
    $post($this->createTestUser(['email' => 'two@example.com']))->assertRedirect();
    expect(Ticket::count())->toBe(3);
});

it('limits refused tokens on the staff API', function () {
    config(['escalated.api.rate_limit' => 2]);
    $try = fn () => $this->withToken('wrong')->getJson('/support/api/v1/tickets');

    $try()->assertUnauthorized();
    $try()->assertUnauthorized();
    $try()->assertStatus(429);
});

it('does not count a refused MCP origin as a refused token', function () {
    config(['escalated.api.rate_limit' => 1]);
    EscalatedSettings::set('mcp_enabled', '1');

    foreach (range(1, 3) as $_) {
        $this->withHeader('Origin', 'https://elsewhere.example')->postJson('/support/api/v1/mcp')->assertForbidden();
    }
});

describe('plugin uploads', function () {
    beforeEach(function () {
        $this->plugins = storage_path('app/plugins-'.uniqid());
        config(['escalated.plugins.path' => $this->plugins]);
        File::ensureDirectoryExists($this->plugins);
        $this->zip = function (array $files) {
            $path = $this->plugins.'.zip';
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($files as $name => $body) {
                $zip->addFromString($name, $body);
            }
            $zip->close();

            return new UploadedFile($path, 'demo.zip', 'application/zip', null, true);
        };
        $this->upload = function (array $files) {
            $this->actingAs($this->createAdmin());

            return app()->make(PluginService::class)->uploadPlugin(($this->zip)($files));
        };
    });
    afterEach(function () {
        File::deleteDirectory($this->plugins);
        File::delete($this->plugins.'.zip');
    });

    it('installs a single folder', function () {
        expect(($this->upload)(['demo/plugin.json' => '{"name":"Demo"}'])['slug'])->toBe('demo')
            ->and(File::exists($this->plugins.'/demo/plugin.json'))->toBeTrue();
    });

    it('refuses a second folder and writes nothing', function () {
        expect(fn () => ($this->upload)(['demo/plugin.json' => '{}', 'other/Plugin.php' => 'x']))->toThrow(RuntimeException::class, 'single folder')
            ->and(File::directories($this->plugins))->toBe([]);
    });

    it('refuses unsigned plugins while a public key is configured', function () {
        config(['escalated.marketplace.public_key_path' => '/keys/marketplace.pem']);

        expect(fn () => ($this->upload)(['demo/plugin.json' => '{}']))->toThrow(RuntimeException::class, 'public key');
        $this->get(route('escalated.admin.plugins.index'))->assertInertia(fn ($page) => $page->where('can_upload', false));
        $this->artisan('escalated:plugin', ['action' => 'install', 'query' => 'demo'])->assertFailed();
    });
});

it('answers 404 on the single sign-on route, however often it is asked, while the feature is off', function () {
    config(['escalated.access.sso' => false]);

    $statuses = collect(range(1, 125))->map(fn () => $this->get('/support/sso/login')->getStatusCode())->unique()->values()->all();

    expect($statuses)->toBe([404]);
});

it('changes a newsletter list as read under the lock, not as loaded before', function () {
    $this->actingAs($this->createAdmin());
    $list = NewsletterList::create(['name' => 'Before', 'kind' => 'static']);
    $guard = new class
    {
        use GuardsNewsletterSending {
            changeList as public;
        }
    };
    // As after a try whose commit failed: the model believes it is saved.
    $list->name = 'After';
    $list->syncOriginal();

    $guard->changeList($list, fn (NewsletterList $locked) => $locked->update(['name' => 'After']));

    expect($list->fresh()->name)->toBe('After');
});

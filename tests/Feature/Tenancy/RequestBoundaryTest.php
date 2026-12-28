<?php

use Escalated\Laravel\Contracts\TenantResolver;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\Workflow;
use Escalated\Laravel\Policies\TicketPolicy;
use Escalated\Laravel\Services\AttachmentService;
use Escalated\Laravel\Services\WorkflowEngine;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tests\Fixtures\TestTenantResolver;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Event::fake([Events\TicketCreated::class, Events\TicketUpdated::class]);
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    $this->agentA = $this->createAgent();
    $this->agentB = $this->createAgent(['email' => 'b@example.test']);
    $this->resolver = new TestTenantResolver;
    $this->resolver->members = ['a' => [$this->agentA->id], 'b' => [$this->agentB->id]];
    app()->instance(TenantResolver::class, $this->resolver);
    config(['escalated.tenancy.enabled' => true]);
    $this->context = app(TenantContext::class);
    [$this->ticketA, $this->tokenA] = $this->context->run('a', fn () => [Ticket::factory()->create(), ApiToken::createToken($this->agentA, 'A', ['agent'])['plainTextToken']]);
    [$this->ticketB, $this->tokenB] = $this->context->run('b', fn () => [Ticket::factory()->create(), ApiToken::createToken($this->agentB, 'B', ['agent'])['plainTextToken']]);
});

it('bootstraps tenant-bound tokens and ignores submitted tenant selection', function () {
    $this->withToken($this->tokenA)->getJson(route('escalated.api.tickets.index', ['tenant_id' => 'b']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', $this->ticketA->reference);
    expect($this->context->current())->toBeNull();
    $this->withToken($this->tokenB)->getJson(route('escalated.api.tickets.index'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', $this->ticketB->reference);
    expect($this->context->current())->toBeNull();
});

it('binds signed attachment downloads to the authenticated tenant as well as the ticket policy', function () {
    Storage::fake('local');
    $url = $this->context->run('a', fn () => app(AttachmentService::class)->store(
        $this->ticketA, UploadedFile::fake()->create('parcel.txt', 1),
    )->url);
    $this->withToken($this->tokenA)->get($url)->assertOk()->assertDownload('parcel.txt');
    expect($this->context->current())->toBeNull();
    $this->withToken($this->tokenB)->get($url)->assertNotFound();
    expect($this->context->current())->toBeNull();
});

it('authorizes presence HTTP bindings and stores presence under the tenant cache namespace', function () {
    $this->resolver->selected = 'a';
    $this->actingAs($this->agentA)->postJson(route('escalated.agent.tickets.presence', $this->ticketA->reference))->assertOk();
    $key = 'escalated.presence.'.$this->ticketA->id.'.'.$this->agentA->id;
    expect(Cache::has($key))->toBeFalse();
    $this->context->run('a', fn () => expect(Cache::get($this->context->cacheKey($key)))
        ->toBe(['id' => $this->agentA->id, 'name' => $this->agentA->name]));
    $this->postJson(route('escalated.agent.tickets.presence', $this->ticketB->reference))->assertNotFound();
    $this->postJson(route('escalated.agent.tickets.typing', $this->ticketB->reference))->assertNotFound();
});

it('rejects foreign ticket bindings and trusted host-token conflicts', function () {
    $this->withToken($this->tokenA)->getJson(route('escalated.api.tickets.show', $this->ticketB->reference))->assertNotFound();
    $this->resolver->selected = 'b';
    $this->withToken($this->tokenA)->getJson(route('escalated.api.tickets.index'))->assertForbidden();
    expect($this->context->current())->toBeNull();
});

it('rejects revoked membership and expired or absent credentials before data queries', function () {
    $this->getJson(route('escalated.api.tickets.index'))->assertUnauthorized();
    $expired = $this->context->run('a', fn () => ApiToken::createToken($this->agentA, 'Expired', ['agent'], now()->subMinute())['plainTextToken']);
    $this->withToken($expired)->getJson(route('escalated.api.tickets.index'))->assertUnauthorized();
    $this->resolver->members['a'] = [];
    $this->withToken($this->tokenA)->getJson(route('escalated.api.tickets.index'))->assertForbidden();
    expect($this->context->current())->toBeNull();
});

it('enforces membership and stored ticket ownership directly in policy', function () {
    $policy = new TicketPolicy;
    expect($policy->viewAny($this->agentA))->toBeFalse();
    $this->context->run('a', function () use ($policy) {
        expect($policy->viewAny($this->agentA))->toBeTrue()
            ->and($policy->viewAny($this->agentB))->toBeFalse()
            ->and($policy->view($this->agentA, $this->ticketA))->toBeTrue()
            ->and($policy->view($this->agentA, $this->ticketB))->toBeFalse()
            ->and($policy->update($this->agentA, $this->ticketB))->toBeFalse();
    });
});

it('limits host directories and OR searches without changing the host model globally', function () {
    $this->context->run('a', function () {
        expect(Escalated::userQuery()->whereKey($this->agentA->id)->orWhere('email', $this->agentB->email)->pluck('id')->all())
            ->toBe([$this->agentA->id]);
        expect(Escalated::findUser($this->agentB->id))->toBeNull();
        expect($this->agentA->newQuery()->count())->toBe(2);
    });
    $this->withToken($this->tokenA)->getJson(route('escalated.api.agents'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->agentA->id);
});

it('denies foreign mobile login and registration without creating host identities', function () {
    $this->resolver->selected = 'a';
    $this->postJson(route('escalated.api.mobile.auth.login'), ['email' => $this->agentB->email, 'password' => 'password'])->assertUnprocessable();
    $this->postJson(route('escalated.api.mobile.auth.login'), ['email' => $this->agentA->email, 'password' => 'password'])->assertOk();
    $this->postJson(route('escalated.api.mobile.auth.register'), [
        'name' => 'New user', 'email' => 'new@example.test', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertForbidden();
    expect($this->agentA->newQuery()->count())->toBe(2);
});

it('assigns workflow candidates on separate host and tenant connections', function () {
    $this->context->run('a', function () {
        $workflow = Workflow::create(['name' => 'Routing', 'trigger_event' => 'ticket.created', 'conditions' => [], 'actions' => []]);
        app(WorkflowEngine::class)->executeAction($workflow, $this->ticketA, [
            'type' => 'assign_agent', 'value' => ['strategy' => 'least_busy'],
        ]);
        expect($this->ticketA->fresh()->assigned_to)->toBe($this->agentA->id);
    });
});

function tenantArticles(TenantContext $context, bool $public): void
{
    foreach (['a', 'b'] as $tenant) {
        $context->run($tenant, function () use ($tenant, $public) {
            EscalatedSettings::set('knowledge_base_enabled', '1');
            EscalatedSettings::set('knowledge_base_public', $public ? '1' : '0');
            EscalatedSettings::set('knowledge_base_feedback_enabled', '1');
            Article::create(['title' => 'Article '.$tenant, 'slug' => 'article-'.$tenant, 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
        });
    }
}

it('selects the tenant of a mobile knowledge base request from its token', function (bool $public) {
    tenantArticles($this->context, $public);
    $url = route('escalated.api.mobile.kb.index');

    $this->withToken($this->tokenA)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'article-a');
    $this->withToken($this->tokenB)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'article-b');
    expect($this->context->current())->toBeNull();

    // Without a usable token or a host account there is no tenant to read.
    $this->withToken('wrong')->getJson($url)->assertForbidden();
    $this->flushHeaders()->getJson($url)->assertForbidden();
})->with(['public' => true, 'private' => false]);

it('reads the public mobile knowledge base of the host account without a valid token', function () {
    tenantArticles($this->context, true);
    $this->resolver->selected = 'a';
    $url = route('escalated.api.mobile.kb.index');

    $this->getJson($url)->assertOk()->assertJsonPath('data.0.slug', 'article-a');
    foreach (['wrong', $this->tokenB] as $token) {
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'article-a');
    }

    // A token of another account does not identify the voter here.
    $rate = route('escalated.api.mobile.kb.rate', 'article-a');
    $this->withToken($this->tokenB)->postJson($rate, ['helpful' => true])->assertOk();
    $this->flushHeaders()->postJson($rate, ['helpful' => true])->assertOk();
    $this->withToken($this->tokenA)->postJson($rate, ['helpful' => true])->assertOk();
    $this->context->run('a', fn () => expect(Article::where('slug', 'article-a')->value('helpful_count'))->toBe(2));
    expect($this->context->current())->toBeNull();
});

it('needs a current member\'s token for the private mobile knowledge base of the host account', function () {
    tenantArticles($this->context, false);
    $this->resolver->selected = 'a';
    $url = route('escalated.api.mobile.kb.index');

    $this->withToken($this->tokenA)->getJson($url)->assertOk()->assertJsonPath('data.0.slug', 'article-a');
    $this->withToken($this->tokenB)->getJson($url)->assertUnauthorized();
    $this->withToken('wrong')->getJson($url)->assertUnauthorized();
    $this->flushHeaders()->getJson($url)->assertUnauthorized();

    $this->resolver->members['a'] = [];
    $this->withToken($this->tokenA)->getJson($url)->assertUnauthorized();
    expect($this->context->current())->toBeNull();
});

it('does not accept a former member\'s token where the resolver still allows references to them', function () {
    tenantArticles($this->context, false);
    $resolver = new class extends TestTenantResolver
    {
        public function canReference(Model $model, string $tenantId): bool
        {
            return true;
        }

        public function scope(Builder $query, string $tenantId): void {}
    };
    $resolver->members = ['a' => []];
    $resolver->selected = 'a';
    app()->instance(TenantResolver::class, $resolver);

    $this->withToken($this->tokenA)->getJson(route('escalated.api.mobile.kb.index'))->assertUnauthorized();
});

it('takes neither the reader nor the tenant from a token that does not work on the mobile API', function () {
    tenantArticles($this->context, true);
    $token = $this->context->run('a', fn () => ApiToken::createToken($this->agentA, 'MCP', ['customer'], kind: McpSettings::TOKEN_KIND)['plainTextToken']);

    $this->withToken($token)->getJson(route('escalated.api.mobile.kb.index'))->assertForbidden();

    $this->resolver->selected = 'a';
    $rate = route('escalated.api.mobile.kb.rate', 'article-a');
    $this->withToken($token)->postJson($rate, ['helpful' => true])->assertOk();
    $this->flushHeaders()->postJson($rate, ['helpful' => true])->assertOk();
    $this->context->run('a', fn () => expect(Article::where('slug', 'article-a')->value('helpful_count'))->toBe(1));
});

it('counts a member whose token has no usable ability as an anonymous reader', function () {
    tenantArticles($this->context, true);
    $this->resolver->selected = 'a';
    $token = $this->context->run('a', fn () => ApiToken::createToken($this->agentA, 'Empty', [])['plainTextToken']);
    $rate = route('escalated.api.mobile.kb.rate', 'article-a');

    $this->withToken($token)->postJson($rate, ['helpful' => true])->assertOk();
    $this->flushHeaders()->postJson($rate, ['helpful' => true])->assertOk();
    $this->context->run('a', fn () => expect(Article::where('slug', 'article-a')->value('helpful_count'))->toBe(1));
});

it('takes no tenant from an optional token without a usable ability', function (array $abilities) {
    tenantArticles($this->context, true);
    $token = $this->context->run('a', fn () => ApiToken::createToken($this->agentA, 'Token', $abilities)['plainTextToken']);
    $this->resolver->agents = ['a' => []];
    $this->resolver->admins = ['a' => []];

    $this->withToken($token)->getJson(route('escalated.api.mobile.kb.index'))->assertForbidden();
})->with(['no abilities' => [[]], 'staff who left' => [['agent', 'admin']]]);

it('accepts the bearer scheme in any letter case', function () {
    tenantArticles($this->context, false);

    foreach (['Bearer', 'bearer'] as $scheme) {
        $this->getJson(route('escalated.api.mobile.kb.index'), ['Authorization' => $scheme.' '.$this->tokenA])->assertOk();
        $this->getJson(route('escalated.api.tickets.index'), ['Authorization' => $scheme.' '.$this->tokenA])->assertOk();
    }

    $misplaced = ['Authorization' => 'Basic Bearer '.$this->tokenA];
    $this->getJson(route('escalated.api.mobile.kb.index'), $misplaced)->assertForbidden();
    $this->resolver->selected = 'a';
    $this->getJson(route('escalated.api.mobile.kb.index'), $misplaced)->assertUnauthorized();
    $this->getJson(route('escalated.api.tickets.index'), $misplaced)->assertUnauthorized();
});

it('goes by the token when the host signed in someone from outside the account', function () {
    tenantArticles($this->context, false);
    $url = route('escalated.api.mobile.kb.index');
    $this->actingAs($this->agentB);

    foreach ([null, 'a'] as $selected) {
        $this->resolver->selected = $selected;
        $this->withToken($this->tokenA)->getJson($url)->assertOk()->assertJsonPath('data.0.slug', 'article-a');
    }
    $this->withToken('wrong')->getJson($url)->assertForbidden();
});

it('signs in the token checked while resolving the tenant, not the host\'s user', function () {
    tenantArticles($this->context, true);
    $this->resolver->selected = 'a';
    $this->actingAs($this->agentB);
    // Revoked once the tenant is resolved.
    ApiToken::retrieved(fn (ApiToken $token) => Escalated::db()->table($token->getTable())->where('id', $token->getKey())->delete());
    $rate = route('escalated.api.mobile.kb.rate', 'article-a');
    $voters = [];
    Event::listen(KeyWritten::class, function ($event) use (&$voters) {
        str_contains($event->key, 'article-vote') && $voters[] = $event->key;
    });

    $this->withToken($this->tokenA)->postJson($rate, ['helpful' => true])->assertOk();
    $this->context->run('a', fn () => Article::where('slug', 'article-a')->firstOrFail()->recordVote(true, $this->agentA->getMorphClass().'|'.$this->agentA->id));

    expect($voters)->toHaveCount(1);
});

it('never falls back to the session when a download names a bearer token', function () {
    Storage::fake('local');
    $url = $this->context->run('a', fn () => app(AttachmentService::class)->store(
        $this->ticketA, UploadedFile::fake()->create('parcel.txt', 1),
    )->url);
    $this->resolver->selected = 'a';
    $this->actingAs($this->agentA)->get($url)->assertOk();

    foreach ([true, false] as $tenancy) {
        config(['escalated.tenancy.enabled' => $tenancy]);
        foreach (['Bearer wrong', 'Basic abc, Bearer wrong', 'Basic abc, Bearer '.$this->tokenA, 'Bearer wrong, Bearer 0'] as $header) {
            $this->actingAs($this->agentA)->get($url, ['Authorization' => $header])->assertUnauthorized();
        }
    }
});

it('limits tokens refused while resolving the tenant per address without stopping valid ones', function () {
    config(['escalated.api.rate_limit' => 4]);
    [$valid, $expired] = $this->context->run('a', fn () => [
        ApiToken::createToken($this->agentA, 'Mobile Login', ['customer'])['plainTextToken'],
        ApiToken::createToken($this->agentA, 'Expired', ['customer'], now()->subMinute())['plainTextToken'],
    ]);
    $former = $this->context->run('b', fn () => ApiToken::createToken($this->agentB, 'Former', ['customer'])['plainTextToken']);
    $this->resolver->members['b'] = [];
    $url = route('escalated.api.mobile.auth.me');
    $with = fn (string $token) => ['Authorization' => 'Bearer '.$token];

    $this->getJson($url)->assertUnauthorized();
    $this->getJson($url, $with($expired))->assertUnauthorized();
    $this->getJson($url, $with($former))->assertForbidden();
    $this->postJson(route('escalated.api.mobile.auth.refresh'), [], $with('unknown'))->assertUnauthorized();

    $this->getJson($url, $with('unknown'))->assertTooManyRequests()->assertHeader('Retry-After');
    $this->postJson(route('escalated.api.mobile.auth.refresh'), [], $with('unknown'))->assertTooManyRequests();
    $this->getJson($url, $with($valid))->assertOk();
    expect($this->context->current())->toBeNull();
});

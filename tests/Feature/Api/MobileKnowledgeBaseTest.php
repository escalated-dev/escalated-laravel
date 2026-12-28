<?php

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\ArticleCategory;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Tests\Fixtures\PlainUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

it('lists mobile knowledge base articles and categories', function () {
    EscalatedSettings::set('knowledge_base_enabled', 'true');
    EscalatedSettings::set('knowledge_base_public', 'true');

    $category = ArticleCategory::create([
        'name' => 'Billing',
        'slug' => 'billing',
    ]);

    Article::create([
        'category_id' => $category->id,
        'title' => 'How billing works',
        'slug' => 'how-billing-works',
        'body' => '<p>Billing details</p>',
        'status' => 'published',
        'published_at' => now(),
    ]);

    $this->getJson('/support/api/v1/mobile/kb/articles')
        ->assertOk()
        ->assertJsonPath('data.0.slug', 'how-billing-works');

    $this->getJson('/support/api/v1/mobile/kb/categories')
        ->assertOk()
        ->assertJsonPath('data.0.slug', 'billing');
});

it('shows a mobile knowledge base article and records feedback', function () {
    EscalatedSettings::set('knowledge_base_enabled', 'true');
    EscalatedSettings::set('knowledge_base_public', 'true');
    EscalatedSettings::set('knowledge_base_feedback_enabled', 'true');

    $article = Article::create([
        'title' => 'Driver payout schedule',
        'slug' => 'driver-payout-schedule',
        'body' => '<p>Weekly payouts</p>',
        'status' => 'published',
        'published_at' => now(),
    ]);

    $this->getJson('/support/api/v1/mobile/kb/articles/driver-payout-schedule')
        ->assertOk()
        ->assertJsonPath('data.slug', 'driver-payout-schedule');

    $this->postJson('/support/api/v1/mobile/kb/articles/driver-payout-schedule/rate', [
        'helpful' => true,
    ])->assertOk();

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('needs a valid token while the knowledge base is private', function (string $method, string $path) {
    EscalatedSettings::set('knowledge_base_public', '0');
    Article::create(['title' => 'Staff handbook', 'slug' => 'staff-handbook', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $url = '/support/api/v1/mobile/kb/'.$path;
    $body = $method === 'POST' ? ['helpful' => true] : [];

    $this->json($method, $url, $body)->assertUnauthorized()->assertDontSee('Staff handbook');
    $this->json($method, $url, $body, ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

    $token = ApiToken::createToken($this->createTestUser(), 'Mobile', ['customer'])['plainTextToken'];
    $this->json($method, $url, $body, ['Authorization' => 'Bearer '.$token])->assertOk();

    EscalatedSettings::set('knowledge_base_enabled', '0');
    $this->json($method, $url, $body)->assertNotFound();
})->with([
    'index' => ['GET', 'articles'],
    'show' => ['GET', 'articles/staff-handbook'],
    'rate' => ['POST', 'articles/staff-handbook/rate'],
    'categories' => ['GET', 'categories'],
]);

it('caps the mobile article page size', function () {
    $this->getJson('/support/api/v1/mobile/kb/articles?per_page=101')->assertJsonValidationErrors('per_page');
    $this->getJson('/support/api/v1/mobile/kb/articles?per_page=0')->assertJsonValidationErrors('per_page');
    $this->getJson('/support/api/v1/mobile/kb/articles?per_page=100')->assertOk()->assertJsonPath('meta.per_page', 100);
});

it('counts one vote per client and article', function () {
    $articles = collect(['one', 'two'])->map(fn ($slug) => Article::create([
        'title' => $slug, 'slug' => $slug, 'body' => 'Text', 'status' => 'published', 'published_at' => now(),
    ]));
    $rate = fn (string $slug, bool $helpful, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson("/support/api/v1/mobile/kb/articles/{$slug}/rate", ['helpful' => $helpful])->assertOk();

    $rate('one', true, '192.0.2.1');
    $rate('one', true, '192.0.2.1');
    $rate('one', false, '192.0.2.1');
    $rate('one', true, '192.0.2.2');
    $rate('two', true, '192.0.2.1');

    expect($articles[0]->fresh()->only(['helpful_count', 'not_helpful_count']))->toBe(['helpful_count' => 2, 'not_helpful_count' => 0])
        ->and($articles[1]->fresh()->helpful_count)->toBe(1);
});

it('counts signed-in readers of a public knowledge base by account', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    [$ann, $bob] = [$this->createTestUser(['email' => 'ann@example.com']), $this->createTestUser(['email' => 'bob@example.com'])];
    $rate = fn (?string $token, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/support/api/v1/mobile/kb/articles/one/rate', ['helpful' => true], $token ? ['Authorization' => 'Bearer '.$token] : [])
        ->assertOk();
    $annToken = ApiToken::createToken($ann, 'Mobile', ['customer'])['plainTextToken'];
    $bobToken = ApiToken::createToken($bob, 'Mobile', ['customer'])['plainTextToken'];

    $rate($annToken, '192.0.2.1');
    $rate($bobToken, '192.0.2.1');
    $rate($annToken, '192.0.2.2');
    expect($article->fresh()->helpful_count)->toBe(2);

    $this->actingAs($ann)->post(route('escalated.customer.kb.feedback', 'one'), ['helpful' => true])->assertRedirect();
    expect($article->fresh()->helpful_count)->toBe(2);
});

it('reads a public knowledge base anonymously when the token is not valid', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $expired = ApiToken::createToken($this->createTestUser(), 'Old', ['customer'], now()->subMinute())['plainTextToken'];

    foreach (['wrong', $expired] as $token) {
        $this->getJson('/support/api/v1/mobile/kb/articles', ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/support/api/v1/mobile/kb/articles/one/rate', ['helpful' => true], ['Authorization' => 'Bearer '.$token])->assertOk();
    }

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('counts a reader without a token by address, not as the user of the host\'s session', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $user = $this->createTestUser();
    $rate = fn () => $this->postJson('/support/api/v1/mobile/kb/articles/one/rate', ['helpful' => true])->assertOk();

    $rate();
    $this->actingAs($user);
    $rate();

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('does not count a repeated vote the cache cannot read back yet', function () {
    $store = new class extends ArrayStore
    {
        public function get($key)
        {
            return null;
        }

        public function add($key, $value, $seconds)
        {
            return parent::get($key) === null && $this->put($key, $value, $seconds);
        }
    };
    Cache::extend('lagging', fn () => Cache::repository($store));
    config(['cache.stores.lagging' => ['driver' => 'lagging'], 'cache.default' => 'lagging']);
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);

    $article->recordVote(true, 'reader');
    $article->recordVote(true, 'reader');

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('lets a reader vote again when the vote could not be saved', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $fail = true;
    Article::updating(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('Database unavailable');
        }
    });

    expect(fn () => $article->recordVote(true, 'reader'))->toThrow(RuntimeException::class, 'Database unavailable');
    $fail = false;
    $article->fresh()->recordVote(true, 'reader');
    $article->fresh()->recordVote(true, 'reader');

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('counts every vote when the cache keeps nothing', function () {
    config(['cache.stores.nothing' => ['driver' => 'null'], 'cache.default' => 'nothing']);
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);

    $article->recordVote(true, 'reader');

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('needs a token that may be used, as a customer or as current staff, for a private knowledge base', function () {
    EscalatedSettings::set('knowledge_base_public', '0');
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    $get = fn ($user, array $abilities) => $this->getJson('/support/api/v1/mobile/kb/articles', [
        'Authorization' => 'Bearer '.ApiToken::createToken($user, 'Token', $abilities)['plainTextToken'],
    ]);
    $agent = $this->createAgent();

    $get($agent, ['customer'])->assertOk();
    $get($agent, ['agent'])->assertOk();
    $get($agent, [])->assertUnauthorized();
    $agent->forceFill(['is_agent' => false])->save();
    $get($agent, ['agent'])->assertUnauthorized();
});

it('lets a reader vote again when saving the vote was cancelled', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $cancel = true;
    Article::updating(function () use (&$cancel) {
        return $cancel ? false : null;
    });

    $article->recordVote(true, 'reader');
    $cancel = false;
    $article->fresh()->recordVote(true, 'reader');

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('takes a vote from staff whose user model is not Ticketable', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    config(['escalated.user_model' => PlainUser::class]);
    Gate::define('escalated-agent', fn ($user) => true);
    $user = PlainUser::findOrFail($this->createAgent()->id);
    $token = ApiToken::createToken($user, 'Staff', ['agent'])['plainTextToken'];

    $this->postJson('/support/api/v1/mobile/kb/articles/one/rate', ['helpful' => true], ['Authorization' => 'Bearer '.$token])->assertOk();

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('remembers a vote under a short key of its own database', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $keys = [];
    Event::listen(KeyWritten::class, function ($event) use (&$keys) {
        $keys[] = $event->key;
    });

    $article->recordVote(true, 'reader');
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'host' => ['db-1', 'db-2']]]);
    $other = (new Article)->setConnection('other')->forceFill(['id' => $article->id]);
    $other->exists = true;
    // That database has no tables, so only the key is written.
    expect(fn () => $other->recordVote(true, 'reader'))->toThrow(QueryException::class);

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and(strlen($keys[0]))->toBeLessThan(120);
});

it('does not record the use of a token it does not accept', function () {
    $new = ApiToken::createToken($this->createTestUser(), 'Empty', []);

    $this->getJson('/support/api/v1/mobile/kb/articles', ['Authorization' => 'Bearer '.$new['plainTextToken']])->assertOk();

    expect($new['token']->fresh()->last_used_at)->toBeNull();
});

it('remembers a vote whichever of the database hosts answers', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    config(['database.connections.hosts' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'read' => ['host' => 'read'],
        'write' => array_map(fn ($number) => ['host' => 'write-'.$number], range(1, 20)),
    ]]);
    $keys = [];
    Event::listen(KeyWritten::class, function ($event) use (&$keys) {
        str_contains($event->key, 'article-vote') && $keys[] = $event->key;
    });

    foreach (range(1, 10) as $attempt) {
        DB::purge('hosts');
        Cache::flush();
        // That database has no tables, so only the key is written.
        expect(fn () => $article->setConnection('hosts')->recordVote(true, 'reader'))->toThrow(QueryException::class);
    }

    expect($keys)->toHaveCount(10)->and(array_unique($keys))->toHaveCount(1);
});

it('counts one vote when a listener fails after the vote was saved', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $fail = true;
    Article::updated(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('Listener failed');
        }
    });

    expect(fn () => $article->recordVote(true, 'reader'))->toThrow(RuntimeException::class, 'Listener failed');
    $fail = false;
    $article->fresh()->recordVote(true, 'reader');

    expect($article->fresh()->helpful_count)->toBe(1);
});

it('tells databases with the same name on different hosts apart, whatever the credentials', function () {
    $article = Article::create(['title' => 'One', 'slug' => 'one', 'body' => 'Text', 'status' => 'published', 'published_at' => now()]);
    $keys = [];
    Event::listen(KeyWritten::class, function ($event) use (&$keys) {
        str_contains($event->key, 'article-vote') && $keys[] = $event->key;
    });

    foreach ([['db-1', 'old'], ['db-1', 'new'], ['db-2', 'new']] as [$host, $password]) {
        Cache::flush();
        // Not in config, as a host that builds its connections itself.
        DB::connectUsing('built', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'host' => $host, 'password' => $password], force: true);
        // That database has no tables, so only the key is written.
        expect(fn () => $article->setConnection('built')->recordVote(true, 'reader'))->toThrow(QueryException::class);
    }

    expect($keys)->toHaveCount(3)->and($keys[1])->toBe($keys[0])->and($keys[2])->not->toBe($keys[0]);
});

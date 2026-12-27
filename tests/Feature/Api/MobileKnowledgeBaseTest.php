<?php

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\ArticleCategory;
use Escalated\Laravel\Models\EscalatedSettings;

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

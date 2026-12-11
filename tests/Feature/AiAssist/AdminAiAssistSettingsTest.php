<?php

/*
 * Admin > Settings > AI assist (docs/ai-assist.md): settings, provider
 * connections, Test connection, Fetch models and the usage log. API keys go
 * in and never come back out.
 */

use Escalated\Laravel\Models\AiConnection;
use Escalated\Laravel\Models\AiRequest;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Services\Ai\AiSettings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

const AI_ADMIN_KEY = 'sk-admin-4b3c2d1e0f9a8877';

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    $this->admin = $this->createAdmin();
});

function aiAdminConnection(array $attributes = []): AiConnection
{
    $connection = new AiConnection(array_merge([
        'name' => 'OpenAI',
        'driver' => 'openai_compatible',
        'base_url' => 'https://api.openai.com/v1',
        'model' => 'gpt-test',
        'is_active' => true,
    ], $attributes));
    $connection->api_key = AI_ADMIN_KEY;
    $connection->save();

    return $connection;
}

function aiInertia(): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => ''];
}

it('renders the page with every setting at its default and no key', function () {
    $connection = aiAdminConnection();

    $response = $this->actingAs($this->admin)->withHeaders(aiInertia())
        ->get(route('escalated.admin.settings.ai'))
        ->assertOk()
        ->assertJsonPath('component', 'Escalated/Admin/Settings/AiAssist')
        ->assertJsonPath('props.settings', [
            'ai_enabled' => false,
            'ai_default_connection_id' => null,
            'ai_feature_suggest_reply' => true,
            'ai_feature_summarize' => true,
            'ai_feature_rewrite' => true,
            'ai_instructions' => '',
            'ai_include_internal_notes' => false,
            'ai_include_customer_email' => false,
            'ai_knowledge_base' => true,
            'ai_max_output_tokens' => 800,
            'ai_temperature' => 0.3,
            'ai_requests_per_minute' => 10,
            'ai_log_content' => false,
        ])
        ->assertJsonPath('props.connections', [[
            'id' => $connection->id,
            'name' => 'OpenAI',
            'driver' => 'openai_compatible',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-test',
            'is_active' => true,
            'api_key_set' => true,
        ]])
        ->assertJsonPath('props.drivers', ['openai_compatible', 'anthropic'])
        ->assertJsonPath('props.usage', []);

    expect($response->getContent())->not->toContain(AI_ADMIN_KEY)
        ->and($response->getContent())->not->toContain($connection->getRawOriginal('api_key'));
});

it('reads config as the fallback until a setting is saved', function () {
    config(['escalated.ai.requests_per_minute' => 25, 'escalated.ai.instructions' => 'From config']);
    $settings = app(AiSettings::class);

    expect($settings->get('ai_requests_per_minute'))->toBe(25)
        ->and($settings->get('ai_instructions'))->toBe('From config');

    $settings->save(['ai_requests_per_minute' => 5]);
    expect($settings->get('ai_requests_per_minute'))->toBe(5);
});

it('saves settings', function () {
    $connection = aiAdminConnection();

    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.update'), [
        'ai_enabled' => true,
        'ai_default_connection_id' => $connection->id,
        'ai_feature_suggest_reply' => true,
        'ai_feature_summarize' => false,
        'ai_feature_rewrite' => true,
        'ai_instructions' => 'Sign off as Support.',
        'ai_include_internal_notes' => true,
        'ai_include_customer_email' => false,
        'ai_knowledge_base' => false,
        'ai_max_output_tokens' => 1200,
        'ai_temperature' => 0.7,
        'ai_requests_per_minute' => 30,
        'ai_log_content' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $settings = app(AiSettings::class)->all();
    expect($settings['ai_enabled'])->toBeTrue()
        ->and($settings['ai_default_connection_id'])->toBe($connection->id)
        ->and($settings['ai_feature_summarize'])->toBeFalse()
        ->and($settings['ai_instructions'])->toBe('Sign off as Support.')
        ->and($settings['ai_include_internal_notes'])->toBeTrue()
        ->and($settings['ai_knowledge_base'])->toBeFalse()
        ->and($settings['ai_max_output_tokens'])->toBe(1200)
        ->and($settings['ai_temperature'])->toBe(0.7)
        ->and($settings['ai_requests_per_minute'])->toBe(30)
        ->and($settings['ai_log_content'])->toBeTrue();
});

it('refuses to turn AI assist on without an active connection, or with an unknown default', function () {
    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.update'), ['ai_enabled' => true])
        ->assertSessionHasErrors('ai_enabled');
    expect(EscalatedSettings::get('ai_enabled'))->toBeNull();

    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.update'), ['ai_default_connection_id' => 999])
        ->assertSessionHasErrors('ai_default_connection_id');

    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.update'), ['ai_temperature' => 5, 'ai_requests_per_minute' => 0])
        ->assertSessionHasErrors(['ai_temperature', 'ai_requests_per_minute']);
});

it('adds a connection with the key encrypted at rest', function () {
    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.connections.store'), [
        'name' => 'OpenRouter',
        'driver' => 'openai_compatible',
        'base_url' => 'https://openrouter.ai/api/v1/',
        'api_key' => AI_ADMIN_KEY,
        'model' => 'openai/gpt-test',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $connection = AiConnection::sole();
    expect($connection->base_url)->toBe('https://openrouter.ai/api/v1')
        ->and($connection->is_active)->toBeTrue()
        ->and($connection->api_key)->toBe(AI_ADMIN_KEY)
        ->and($connection->getRawOriginal('api_key'))->not->toBe(AI_ADMIN_KEY)
        ->and($connection->getRawOriginal('api_key'))->not->toContain(AI_ADMIN_KEY)
        ->and($connection->toArray())->not->toHaveKey('api_key');
});

it('adds a local connection without a key', function () {
    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.connections.store'), [
        'name' => 'Ollama',
        'driver' => 'openai_compatible',
        'base_url' => 'http://localhost:11434/v1',
        'model' => 'llama3.2',
    ])->assertSessionHasNoErrors();

    expect(AiConnection::sole()->hasApiKey())->toBeFalse();
});

it('validates connections', function () {
    $this->actingAs($this->admin)->post(route('escalated.admin.settings.ai.connections.store'), [
        'name' => '',
        'driver' => 'gemini_native',
        'base_url' => 'ftp://example.com',
        'model' => '',
    ])->assertSessionHasErrors(['name', 'driver', 'base_url', 'model']);

    expect(AiConnection::count())->toBe(0);
});

it('keeps the stored key when the edit leaves it blank or masked, and replaces or clears it on request', function () {
    $connection = aiAdminConnection();
    $fields = ['name' => 'Renamed', 'driver' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-new', 'is_active' => true];

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['api_key' => ''])
        ->assertSessionHasNoErrors();
    $connection->refresh();
    expect($connection->name)->toBe('Renamed')->and($connection->model)->toBe('gpt-new')->and($connection->api_key)->toBe(AI_ADMIN_KEY);

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['api_key' => '********']);
    expect($connection->refresh()->api_key)->toBe(AI_ADMIN_KEY);

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['api_key' => 'sk-new-key']);
    expect($connection->refresh()->api_key)->toBe('sk-new-key');

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['clear_api_key' => true]);
    expect($connection->refresh()->hasApiKey())->toBeFalse();
});

it('deletes a connection and clears it as the default', function () {
    $connection = aiAdminConnection();
    app(AiSettings::class)->save(['ai_default_connection_id' => $connection->id]);

    $this->actingAs($this->admin)->delete(route('escalated.admin.settings.ai.connections.destroy', $connection->id))
        ->assertRedirect();

    expect(AiConnection::count())->toBe(0)
        ->and(app(AiSettings::class)->get('ai_default_connection_id'))->toBeNull();
});

it('tests a saved connection with a one-line prompt and never returns the key', function () {
    Http::fake(['*' => Http::response(['model' => 'gpt-test', 'choices' => [['message' => ['content' => 'OK']]]])]);
    $connection = aiAdminConnection();

    $response = $this->actingAs($this->admin)
        ->postJson(route('escalated.admin.settings.ai.test'), ['connection_id' => $connection->id])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('model', 'gpt-test');

    expect($response->getContent())->not->toContain(AI_ADMIN_KEY);
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer '.AI_ADMIN_KEY)
        && str_contains($request->data()['messages'][1]['content'], 'OK'));
    expect(AiRequest::count())->toBe(0);
});

it('tests unsaved form values, using the saved key when the form leaves it blank', function () {
    Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'OK']]])]);
    $connection = aiAdminConnection(['name' => 'Anthropic', 'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'model' => 'claude-old']);

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.test'), [
        'connection_id' => $connection->id,
        'driver' => 'anthropic',
        'base_url' => 'https://api.anthropic.com/v1',
        'model' => 'claude-test',
        'api_key' => '',
    ])->assertOk()->assertJsonPath('ok', true);

    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.anthropic.com/v1/messages'
        && $request->hasHeader('x-api-key', AI_ADMIN_KEY)
        && $request->data()['model'] === 'claude-test');

    // The saved connection itself did not change.
    expect($connection->refresh()->model)->toBe('claude-old');
});

it('reports the provider error from a test', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'The model `gpt-nope` does not exist']], 404)]);

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.test'), [
        'driver' => 'openai_compatible',
        'base_url' => 'https://api.openai.com/v1',
        'model' => 'gpt-nope',
        'api_key' => 'sk-x',
    ])->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('message', 'The provider answered 404: The model `gpt-nope` does not exist');
});

it('fetches the model list from either driver', function () {
    Http::fake([
        'https://api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-b'], ['id' => 'gpt-a'], ['id' => 'gpt-a']]]),
        'https://api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-z', 'type' => 'model'], ['id' => 'claude-a', 'type' => 'model']]]),
    ]);
    $connection = aiAdminConnection();

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.models'), ['connection_id' => $connection->id])
        ->assertOk()->assertExactJson(['models' => ['gpt-a', 'gpt-b']]);

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.models'), [
        'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'api_key' => 'sk-ant-x',
    ])->assertOk()->assertExactJson(['models' => ['claude-a', 'claude-z']]);

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.anthropic.com/v1/models')
        && $request->hasHeader('x-api-key', 'sk-ant-x')
        && $request->hasHeader('anthropic-version', '2023-06-01'));
});

it('answers 422 when the model list cannot be fetched', function () {
    Http::fake(['*' => Http::response('<html>Bad gateway</html>', 502)]);

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.models'), [
        'driver' => 'openai_compatible', 'base_url' => 'https://example.test/v1',
    ])->assertStatus(422)->assertJsonPath('message', 'The provider answered 502.');
});

it('lists the last 100 requests without their content', function () {
    $connection = aiAdminConnection();
    $agent = $this->createAgent(['name' => 'Agent Smith']);
    foreach (range(1, 101) as $n) {
        AiRequest::create([
            'user_id' => $agent->id, 'ai_connection_id' => $connection->id, 'feature' => 'summarize', 'model' => 'gpt-test',
            'input_tokens' => 10, 'output_tokens' => 5, 'duration_ms' => 400, 'status' => 'success',
            'prompt' => 'PROMPT TEXT', 'response' => 'RESPONSE TEXT',
        ]);
    }

    $response = $this->actingAs($this->admin)->getJson(route('escalated.admin.settings.ai.usage'))->assertOk();

    expect($response->json('data'))->toHaveCount(100)
        ->and($response->json('data.0'))->toMatchArray([
            'agent' => 'Agent Smith', 'feature' => 'summarize', 'connection' => 'OpenAI', 'model' => 'gpt-test',
            'input_tokens' => 10, 'output_tokens' => 5, 'duration_ms' => 400, 'status' => 'success', 'error' => null,
        ])
        ->and($response->getContent())->not->toContain('PROMPT TEXT')
        ->and($response->getContent())->not->toContain('RESPONSE TEXT');
});

it('keeps agents out of the admin AI routes', function () {
    Http::fake();
    $agent = $this->createAgent();
    $connection = aiAdminConnection();

    $this->actingAs($agent)->get(route('escalated.admin.settings.ai'))->assertForbidden();
    $this->actingAs($agent)->post(route('escalated.admin.settings.ai.update'), ['ai_enabled' => true])->assertForbidden();
    $this->actingAs($agent)->postJson(route('escalated.admin.settings.ai.test'), ['connection_id' => $connection->id])->assertForbidden();
    $this->actingAs($agent)->postJson(route('escalated.admin.settings.ai.models'), ['connection_id' => $connection->id])->assertForbidden();
    $this->actingAs($agent)->getJson(route('escalated.admin.settings.ai.usage'))->assertForbidden();

    Http::assertNothingSent();
});

it('never sends a saved key to a different server without the key being typed again', function () {
    Http::fake();
    $connection = aiAdminConnection();
    $fields = ['name' => 'OpenAI', 'driver' => 'openai_compatible', 'model' => 'gpt-test', 'is_active' => true];

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.test'), [
        'connection_id' => $connection->id, 'base_url' => 'https://attacker.example/v1',
    ])->assertStatus(422)->assertJsonPath('message', 'Enter the API key again when you change the server it is sent to.');

    $this->actingAs($this->admin)->postJson(route('escalated.admin.settings.ai.models'), [
        'connection_id' => $connection->id, 'base_url' => 'https://attacker.example/v1',
    ])->assertStatus(422);

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['base_url' => 'https://attacker.example/v1'])
        ->assertSessionHasErrors('api_key');
    expect($connection->refresh()->base_url)->toBe('https://api.openai.com/v1');

    Http::assertNothingSent();

    // A new path on the same server keeps the key, and so does a new key on a new server.
    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['base_url' => 'https://api.openai.com/v2'])
        ->assertSessionHasNoErrors();
    expect($connection->refresh()->api_key)->toBe(AI_ADMIN_KEY);

    $this->actingAs($this->admin)->put(route('escalated.admin.settings.ai.connections.update', $connection->id), $fields + ['base_url' => 'https://other.example/v1', 'api_key' => 'sk-other'])
        ->assertSessionHasNoErrors();
    expect($connection->refresh()->api_key)->toBe('sk-other');
});

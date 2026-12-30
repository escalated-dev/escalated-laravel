<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Controllers\Concerns\KeepsSecretsOutOfSession;
use Escalated\Laravel\Models\AiConnection;
use Escalated\Laravel\Models\AiRequest;
use Escalated\Laravel\Services\Ai\AiDrivers;
use Escalated\Laravel\Services\Ai\AiProviderException;
use Escalated\Laravel\Services\Ai\AiSettings;
use Escalated\Laravel\Support\SecretMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin > Settings > AI assist (docs/ai-assist.md): the settings, the
 * provider connections, "Test connection", "Fetch models" and the usage log.
 *
 * API keys go in and never come out: the page sees `api_key_set` only, and a
 * blank (or masked) key on edit keeps the stored one.
 */
class AiAssistSettingsController extends Controller
{
    use KeepsSecretsOutOfSession;

    public const USAGE_LIMIT = 100;

    protected const KEY_AGAIN = 'Enter the API key again when you change the server it is sent to.';

    public function __construct(
        protected EscalatedUiRenderer $renderer,
        protected AiSettings $settings,
        protected AiDrivers $drivers,
    ) {}

    public function index(): mixed
    {
        return $this->renderer->render('Escalated/Admin/Settings/AiAssist', [
            'settings' => $this->settings->all(),
            'connections' => AiConnection::query()->orderBy('id')->get()->map->toAdminArray()->values(),
            'drivers' => AiConnection::DRIVERS,
            'usage' => $this->usageRows(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'ai_default_connection_id' => ['nullable', 'integer'],
            'ai_feature_suggest_reply' => ['sometimes', 'boolean'],
            'ai_feature_summarize' => ['sometimes', 'boolean'],
            'ai_feature_rewrite' => ['sometimes', 'boolean'],
            'ai_instructions' => ['nullable', 'string', 'max:5000'],
            'ai_include_internal_notes' => ['sometimes', 'boolean'],
            'ai_include_customer_email' => ['sometimes', 'boolean'],
            'ai_knowledge_base' => ['sometimes', 'boolean'],
            'ai_max_output_tokens' => ['sometimes', 'integer', 'min:50', 'max:32000'],
            'ai_temperature' => ['sometimes', 'numeric', 'min:0', 'max:2'],
            'ai_requests_per_minute' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'ai_log_content' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('ai_default_connection_id', $validated) && $validated['ai_default_connection_id'] !== null
            && ! AiConnection::query()->whereKey($validated['ai_default_connection_id'])->exists()) {
            return back()->withErrors(['ai_default_connection_id' => 'Choose one of the connections below.']);
        }

        if (($validated['ai_enabled'] ?? false) && ! AiConnection::query()->where('is_active', true)->exists()) {
            return back()->withErrors(['ai_enabled' => 'Add an active connection before turning AI assist on.']);
        }

        foreach (['ai_enabled', 'ai_feature_suggest_reply', 'ai_feature_summarize', 'ai_feature_rewrite',
            'ai_include_internal_notes', 'ai_include_customer_email', 'ai_knowledge_base', 'ai_log_content'] as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = (bool) $validated[$key];
            }
        }
        if (array_key_exists('ai_instructions', $validated)) {
            $validated['ai_instructions'] = (string) ($validated['ai_instructions'] ?? '');
        }

        $this->settings->save($validated);

        return back()->with('success', 'AI assist settings updated.');
    }

    public function storeConnection(Request $request): RedirectResponse
    {
        $data = $this->withoutKeeping(['api_key'], $request, fn () => $this->validateConnection($request));
        $connection = new AiConnection($data);
        $connection->api_key = $this->keyFrom($request) ?: null;
        $connection->save();

        return back()->with('success', 'Connection added.');
    }

    public function updateConnection(AiConnection $connection, Request $request): RedirectResponse
    {
        return $this->withoutKeeping(['api_key'], $request, fn () => $this->saveConnection($connection, $request));
    }

    protected function saveConnection(AiConnection $connection, Request $request): RedirectResponse
    {
        $savedBaseUrl = $connection->base_url;
        $connection->fill($this->validateConnection($request));

        if ($request->boolean('clear_api_key')) {
            $connection->api_key = null;
        } elseif (($key = $this->keyFrom($request)) !== '') {
            $connection->api_key = $key;
        } elseif ($connection->hasApiKey() && $this->movesKey($savedBaseUrl, $connection->base_url)) {
            throw ValidationException::withMessages(['api_key' => self::KEY_AGAIN]);
        }

        $connection->save();

        return back()->with('success', 'Connection updated.');
    }

    public function destroyConnection(AiConnection $connection): RedirectResponse
    {
        if ($this->settings->get('ai_default_connection_id') === (int) $connection->getKey()) {
            $this->settings->save(['ai_default_connection_id' => null]);
        }

        $connection->delete();

        return back()->with('success', 'Connection deleted.');
    }

    /**
     * Send a one-line prompt. Takes a saved connection (`connection_id`), the
     * form's unsaved fields, or both (a blank key then uses the saved one).
     */
    public function test(Request $request): JsonResponse
    {
        $connection = $this->withoutKeeping(['api_key'], $request, fn () => $this->connectionFromRequest($request, requireModel: true));
        $started = hrtime(true);

        try {
            $result = $this->drivers->for($connection)->complete(
                $connection,
                'You are checking that an API connection works. Answer with the single word OK.',
                'Reply with OK.',
                max(16, min(200, $this->settings->get('ai_max_output_tokens'))),
                $this->settings->get('ai_temperature'),
            );
        } catch (AiProviderException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Connected. The model answered in '.(int) ((hrtime(true) - $started) / 1_000_000).' ms.',
            'model' => $result->model ?? $connection->model,
        ]);
    }

    /** GET {base}/models, for the "Fetch models" button. */
    public function models(Request $request): JsonResponse
    {
        $connection = $this->withoutKeeping(['api_key'], $request, fn () => $this->connectionFromRequest($request, requireModel: false));

        try {
            return response()->json(['models' => $this->drivers->for($connection)->models($connection)]);
        } catch (AiProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function usage(): JsonResponse
    {
        return response()->json(['data' => $this->usageRows()]);
    }

    /** The last 100 requests, newest first. Never the prompt or response text. */
    protected function usageRows(): array
    {
        $rows = AiRequest::query()->with('aiConnection')->latest('id')->limit(self::USAGE_LIMIT)->get();

        $ids = $rows->pluck('user_id')->filter()->unique()->values();
        $users = $ids->isEmpty() ? collect() : Escalated::userQuery()
            ->whereIn(Escalated::newUserModel()->getKeyName(), $ids->all())
            ->get()
            ->keyBy(fn ($user) => (string) $user->getKey());

        return $rows->map(fn (AiRequest $row) => [
            'id' => (int) $row->id,
            'created_at' => $row->created_at?->toIso8601String(),
            'agent' => $row->user_id !== null
                ? (Escalated::userDisplayName($users->get((string) $row->user_id)) ?? '#'.$row->user_id)
                : null,
            'feature' => $row->feature,
            'connection' => $row->aiConnection?->name,
            'model' => $row->model,
            'input_tokens' => $row->input_tokens,
            'output_tokens' => $row->output_tokens,
            'duration_ms' => $row->duration_ms,
            'status' => $row->status,
            'error' => $row->error,
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    protected function validateConnection(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', 'string', Rule::in(AiConnection::DRIVERS)],
            'base_url' => ['required', 'string', 'max:500', 'url:http,https'],
            'api_key' => ['nullable', 'string', 'max:2000'],
            'model' => ['required', 'string', 'max:200'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return [
            'name' => $validated['name'],
            'driver' => $validated['driver'],
            'base_url' => rtrim($validated['base_url'], '/'),
            'model' => trim($validated['model']),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ];
    }

    /** The key the admin typed, or '' for "keep the stored key". */
    /**
     * Whether a saved key would go to a different host than it was saved for.
     * A key is never sent to a new host unless the admin types it again, so
     * an admin who cannot read the key cannot redirect it somewhere they can.
     */
    protected function movesKey(?string $from, ?string $to): bool
    {
        $host = fn (?string $url) => strtolower((string) parse_url((string) $url, PHP_URL_SCHEME).'://'.parse_url((string) $url, PHP_URL_HOST).':'.parse_url((string) $url, PHP_URL_PORT));

        return $host($from) !== $host($to);
    }

    protected function keyFrom(Request $request): string
    {
        $key = trim((string) $request->input('api_key', ''));

        return SecretMask::isMasked($key) ? '' : $key;
    }

    protected function connectionFromRequest(Request $request, bool $requireModel): AiConnection
    {
        $request->validate([
            'connection_id' => ['nullable', 'integer'],
            'driver' => ['required_without:connection_id', 'nullable', 'string', Rule::in(AiConnection::DRIVERS)],
            'base_url' => ['required_without:connection_id', 'nullable', 'string', 'max:500', 'url:http,https'],
            'api_key' => ['nullable', 'string', 'max:2000'],
            'model' => [$requireModel ? 'required_without:connection_id' : 'nullable', 'nullable', 'string', 'max:200'],
        ]);

        $saved = $request->filled('connection_id')
            ? AiConnection::query()->findOrFail($request->integer('connection_id'))
            : null;

        $connection = $saved ? $saved->replicate() : new AiConnection;
        foreach (['driver', 'base_url', 'model'] as $field) {
            if ($request->filled($field)) {
                $connection->{$field} = $field === 'base_url' ? rtrim((string) $request->input($field), '/') : trim((string) $request->input($field));
            }
        }
        if (($key = $this->keyFrom($request)) !== '') {
            $connection->api_key = $key;
        } elseif ($saved?->hasApiKey() && $this->movesKey($saved->base_url, $connection->base_url)) {
            abort(response()->json(['message' => self::KEY_AGAIN], 422));
        }
        if ($requireModel && trim((string) $connection->model) === '') {
            abort(response()->json(['message' => 'Enter a model first.'], 422));
        }

        return $connection;
    }
}

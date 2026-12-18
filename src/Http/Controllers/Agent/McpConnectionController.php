<?php

namespace Escalated\Laravel\Http\Controllers\Agent;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\McpSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * "Connect an AI assistant": the agent's own MCP tokens (docs/mcp.md).
 *
 * Creating one answers JSON with the plain-text token, once: it is never
 * stored or shown again (only its hash is kept). The tokens are staff API
 * tokens of kind `mcp` with the `agent` ability, named "MCP: <name>", and
 * work only on the MCP endpoint. Every route answers 404 while MCP is off.
 */
class McpConnectionController extends Controller
{
    public const NAME_MAX = 64;

    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(Request $request): mixed
    {
        abort_unless(McpSettings::enabled(), 404);

        return $this->renderer->render('Escalated/Agent/ConnectAiAssistant', [
            'mcp_url' => McpSettings::endpointUrl(),
            'tokens' => $this->ownTokens($request)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (ApiToken $token) => $this->present($token))
                ->values()
                ->all(),
            'create_url' => route('escalated.agent.mcp.tokens.store'),
            'revoke_url_template' => route('escalated.agent.mcp.tokens.destroy', ['token' => '__ID__']),
            'settings' => [
                'allow_customer_replies' => McpSettings::allowCustomerReplies(),
                'allow_ticket_updates' => McpSettings::allowTicketUpdates(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(McpSettings::enabled(), 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:'.self::NAME_MAX, 'regex:/\S/'],
        ]);

        $result = ApiToken::createToken(
            $request->user(),
            McpSettings::TOKEN_NAME_PREFIX.trim($validated['name']),
            ['agent'],
            null,
            McpSettings::TOKEN_KIND,
        );

        return response()->json([
            'token' => $this->present($result['token']),
            'plain_text_token' => $result['plainTextToken'],
            'mcp_url' => McpSettings::endpointUrl(),
        ], 201)->header('Cache-Control', 'no-store');
    }

    /** Another user's token, or one that is not an MCP token, is a 404. */
    public function destroy(Request $request, string $token): JsonResponse|RedirectResponse
    {
        abort_unless(McpSettings::enabled(), 404);

        $this->ownTokens($request)->whereKey($token)->firstOrFail()->delete();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Token revoked.']);
        }

        return redirect()->back(303, [], route('escalated.agent.mcp.index'));
    }

    protected function ownTokens(Request $request)
    {
        $user = $request->user();

        return ApiToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->where('kind', McpSettings::TOKEN_KIND);
    }

    /** @return array{id: int, name: string, created_at: ?string, last_used_at: ?string, expires_at: ?string} */
    protected function present(ApiToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => str_starts_with($token->name, McpSettings::TOKEN_NAME_PREFIX)
                ? substr($token->name, strlen(McpSettings::TOKEN_NAME_PREFIX))
                : $token->name,
            'created_at' => $token->created_at?->toIso8601String(),
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'expires_at' => $token->expires_at?->toIso8601String(),
        ];
    }
}

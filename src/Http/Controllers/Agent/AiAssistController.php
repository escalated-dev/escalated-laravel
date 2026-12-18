<?php

namespace Escalated\Laravel\Http\Controllers\Agent;

use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\Ai\AiAssist;
use Escalated\Laravel\Services\Ai\AiProviderException;
use Escalated\Laravel\Services\Ai\AiSettings;
use Escalated\Laravel\Support\TicketVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * AI assist for agents (docs/ai-assist.md). Each endpoint answers 404 while
 * AI assist or its feature is off, 429 over the per-agent rate limit and 422
 * with a readable message when the provider fails. Nothing is sent or saved
 * on the ticket: the answer goes back to the agent's browser only.
 */
class AiAssistController extends Controller
{
    public function __construct(
        protected AiSettings $settings,
        protected AiAssist $assist,
    ) {}

    public function suggestReply(Ticket $ticket, Request $request): JsonResponse
    {
        return $this->answer('suggest_reply', $request, $ticket,
            fn () => ['draft' => $this->assist->suggestReply($ticket, $request->user())]);
    }

    public function summarize(Ticket $ticket, Request $request): JsonResponse
    {
        return $this->answer('summarize', $request, $ticket,
            fn () => ['summary' => $this->assist->summarize($ticket, $request->user())]);
    }

    public function rewrite(Request $request): JsonResponse
    {
        abort_unless($this->settings->featureEnabled('rewrite'), 404);

        $validated = $request->validate([
            'text' => ['required', 'string', 'max:'.AiAssist::MAX_REWRITE_CHARACTERS],
            'action' => ['required', 'string', Rule::in(AiAssist::REWRITE_ACTIONS)],
            'language' => ['nullable', 'required_if:action,translate', 'string', 'max:60'],
        ]);

        return $this->answer('rewrite', $request, null, fn () => ['text' => $this->assist->rewrite(
            $validated['text'], $validated['action'], $validated['language'] ?? null, $request->user(),
        )]);
    }

    /** @param callable(): array<string, string> $call */
    private function answer(string $feature, Request $request, ?Ticket $ticket, callable $call): JsonResponse
    {
        abort_unless($this->settings->featureEnabled($feature), 404);

        // The route's ticket lookup already applies visibility; this keeps the
        // check here too, so the endpoint never relies on that alone.
        if ($ticket !== null) {
            abort_unless(TicketVisibility::allows($request->user(), $ticket), 404);
            abort_unless(Gate::forUser($request->user())->allows('view', $ticket), 403);
        }

        if (! $this->assist->attempt($request->user())) {
            return response()->json(
                ['message' => 'Too many AI requests. Try again in a minute.'],
                429,
                ['Retry-After' => (string) $this->assist->retryAfter($request->user())],
            );
        }

        try {
            return response()->json($call());
        } catch (AiProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}

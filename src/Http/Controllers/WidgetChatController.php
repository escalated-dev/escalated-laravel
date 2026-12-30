<?php

namespace Escalated\Laravel\Http\Controllers;

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\ChatAvailabilityService;
use Escalated\Laravel\Services\ChatSessionService;
use Escalated\Laravel\Services\CustomerPresenceTracker;
use Escalated\Laravel\Services\GuestAccess;
use Escalated\Laravel\Support\RequesterDepartments;
use Escalated\Laravel\Support\WidgetMetadata;
use Escalated\Laravel\Support\WidgetVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class WidgetChatController extends Controller
{
    public function __construct(
        protected ChatSessionService $chatSessionService,
        protected ChatAvailabilityService $availabilityService
    ) {}

    /**
     * Check if chat is available for a department.
     */
    public function availability(Request $request): JsonResponse
    {
        if (! EscalatedSettings::getBool('chat_enabled', false)) {
            // The widget reads `message`; `reason` is kept for older clients.
            return response()->json(['available' => false, 'message' => 'Chat is disabled.', 'reason' => 'Chat is disabled.']);
        }

        $departmentId = $request->input('department_id') ? (int) $request->input('department_id') : null;
        $available = $this->availabilityService->isAvailable($departmentId);

        return response()->json(['available' => $available]);
    }

    /**
     * Start a new chat session.
     */
    public function start(Request $request): JsonResponse
    {
        if (! EscalatedSettings::getBool('chat_enabled', false)) {
            return response()->json(['message' => 'Chat is disabled.'], 404);
        }

        $visitor = WidgetVisitor::trusted($request);
        $validated = $request->validate([
            ...($visitor === null ? [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'verification_id' => ['required', 'uuid'],
                'verification_code' => ['required', 'string', 'max:16'],
            ] : []),
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'department_id' => RequesterDepartments::rules(widget: true),
            ...WidgetMetadata::rules(),
        ]);
        $validated['metadata'] = WidgetMetadata::fromRequest($request);

        // A signed-in visitor chats as their own account: its name and email,
        // and the chat's ticket is linked to it.
        $result = $visitor === null
            ? $this->chatSessionService->startChat($validated)
            : $this->chatSessionService->startChatWithoutCode([...$validated, ...WidgetVisitor::identity($visitor)], $visitor);

        if ($ticket = Ticket::query()->withoutGlobalScopes()->where('reference', $result['ticket_reference'] ?? null)->first()) {
            $this->recordPresence($ticket);
        }

        return response()->json($result, 201);
    }

    /**
     * Send a customer message.
     */
    public function message(string $sessionId, Request $request): JsonResponse
    {
        $session = $this->guestSession($sessionId);

        if ($session->status === ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat has ended.'], 422);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);

        // On a ticket with a requester (guest_policy_mode = guest_user) the
        // visitor's message is the requester's, so the reply listeners treat
        // it as the customer's own rather than as someone else's reply.
        $ticket = $session->ticket;
        $requester = $ticket->requester_id !== null ? $ticket->requester : null;

        $reply = $this->chatSessionService->sendMessage($session, $validated['body'], $requester, false);

        return response()->json(['message' => 'Message sent.', 'reply_id' => $reply->id]);
    }

    /**
     * Customer typing indicator.
     */
    public function typing(string $sessionId): JsonResponse
    {
        $session = $this->guestSession($sessionId);

        if ($session->status === ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat has ended.'], 422);
        }

        $this->chatSessionService->updateTyping($session, false);

        return response()->json(['message' => 'Typing updated.']);
    }

    /**
     * Customer ends the chat.
     */
    public function end(string $sessionId): JsonResponse
    {
        $session = $this->guestSession($sessionId);

        if ($session->status === ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat has already ended.'], 422);
        }

        $this->chatSessionService->endChat($session, 'customer');

        return response()->json(['message' => 'Chat ended.']);
    }

    /**
     * Rate a completed chat.
     */
    public function rate(string $sessionId, Request $request): JsonResponse
    {
        $session = $this->guestSession($sessionId);

        if ($session->status !== ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat must be ended before rating.'], 422);
        }

        if ($session->rating !== null) {
            return response()->json(['message' => 'This chat has already been rated.'], 422);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $this->chatSessionService->rateChat($session, $validated['rating'], $validated['comment'] ?? null)) {
            return response()->json(['message' => 'This chat has already been rated.'], 422);
        }

        return response()->json(['message' => 'Rating submitted.']);
    }

    public function messages(string $sessionId): JsonResponse
    {
        $session = $this->guestSession($sessionId);
        $messages = $session->ticket->replies()->where('is_internal_note', false)
            ->with('author')->latest('id')->limit(100)->get()->reverse()->values()
            ->map(function ($reply) use ($session) {
                $isAgent = $session->ticket->isChatAgentReply($reply);

                return [
                    'id' => $reply->id, 'body' => $reply->body,
                    'is_agent' => $isAgent,
                    'author' => ['name' => $isAgent ? ($reply->author?->name ?? 'Support') : ($session->ticket->guest_name ?? $reply->author?->name)],
                    'created_at' => $reply->created_at->toIso8601String(),
                ];
            });

        return response()->json([
            'messages' => $messages,
            'agent' => $session->agent ? ['name' => $session->agent->name] : null,
            'typing' => $session->agent_typing_at?->gt(now()->subSeconds(5)) ? $session->agent?->name : null,
            'ended' => $session->status === ChatSessionStatus::Ended,
        ]);
    }

    protected function guestSession(string $token): ChatSession
    {
        $ticket = app(GuestAccess::class)->resolve($token, 'chat');
        $this->recordPresence($ticket);

        return ChatSession::where('ticket_id', $ticket->id)->where('customer_session_id', hash('sha256', $token))->firstOrFail();
    }

    /** The guest is on the site (agent pages show them online). */
    private function recordPresence(Ticket $ticket): void
    {
        try {
            app(CustomerPresenceTracker::class)->seeTicketCustomer($ticket);
        } catch (\Throwable) {
            // Presence is a hint; it never breaks the chat.
        }
    }
}

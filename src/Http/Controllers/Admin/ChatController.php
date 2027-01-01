<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Http\Controllers\Concerns\AuthorizesTickets;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Services\ChatSessionService;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\AgentStatus;
use Escalated\Laravel\Support\PageUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ChatController extends Controller
{
    use AuthorizesTickets;

    public function __construct(
        protected ChatSessionService $chatSessionService
    ) {}

    /**
     * List active chats for the current agent.
     */
    public function index(Request $request): JsonResponse
    {
        $sessions = ChatSession::active()
            ->forAgent($request->user()->id)
            ->with(['ticket', 'agent'])
            ->latest('started_at')
            ->get()
            ->filter(fn (ChatSession $session) => ! $session->ticket || $this->canViewTicket($session->ticket))
            ->values();

        return response()->json(['sessions' => PageUsers::limit($sessions)]);
    }

    /**
     * List waiting/unassigned chats (queue).
     */
    public function queue(): JsonResponse
    {
        $sessions = ChatSession::waiting()
            ->with(['ticket'])
            ->oldest('started_at')
            ->get()
            ->filter(fn (ChatSession $session) => ! $session->ticket || $this->canViewTicket($session->ticket))
            ->values();

        return response()->json(['sessions' => PageUsers::limit($sessions)]);
    }

    /**
     * Accept a chat from the queue.
     */
    public function accept(ChatSession $session, Request $request): JsonResponse
    {
        $this->authorizeChat($session);

        if (! $this->chatSessionService->acceptChat($session, $request->user()->id)) {
            return response()->json(['message' => 'Chat is not in the queue.'], 422);
        }

        return response()->json(['message' => 'Chat accepted.', 'session' => $session->fresh()]);
    }

    /**
     * End a chat session.
     */
    public function end(ChatSession $session, Request $request): JsonResponse
    {
        $this->authorizeChat($session);

        if ($session->status === ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat is already ended.'], 422);
        }

        $this->chatSessionService->endChat($session, 'agent');

        return response()->json(['message' => 'Chat ended.']);
    }

    /**
     * Transfer a chat to another agent or department.
     */
    public function transfer(ChatSession $session, Request $request): JsonResponse
    {
        $this->authorizeChat($session);

        $validated = $request->validate([
            'agent_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
        ]);

        if (empty($validated['agent_id']) && empty($validated['department_id'])) {
            return response()->json(['message' => 'Provide an agent_id or department_id.'], 422);
        }

        if ($session->status === ChatSessionStatus::Ended) {
            return response()->json(['message' => 'Chat has ended.'], 422);
        }

        $this->chatSessionService->transferChat(
            $session,
            $validated['agent_id'] ?? null,
            $validated['department_id'] ?? null
        );

        return response()->json(['message' => 'Chat transferred.', 'session' => $session->fresh()]);
    }

    /**
     * Set agent chat status (online/away/offline).
     */
    public function updateStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:online,away,offline'],
        ]);

        // The same field as the agent route (escalated.agent.status); this route is kept as an alias.
        AgentStatus::set($request->user(), ChatStatus::from($validated['status']));

        return response()->json(['message' => 'Status updated.', 'chat_status' => $validated['status'], 'agent_status' => $validated['status']]);
    }

    /**
     * Send a message in a chat session (creates a reply on the ticket).
     */
    public function message(ChatSession $session, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'is_internal_note' => ['sometimes', 'boolean'],
        ]);

        abort_unless($session->ticket !== null, 404);
        $this->authorizeTicket($this->messageAbility($request), $session->ticket);

        // The chat composer can write internal notes too. A note goes on the
        // ticket only and is never sent to the visitor.
        if ($request->boolean('is_internal_note')) {
            $note = app(TicketService::class)->addNote($session->ticket, $request->user(), $validated['body']);

            return response()->json(['message' => 'Note added.', 'reply_id' => $note->id]);
        }

        $reply = $this->chatSessionService->sendMessage(
            $session,
            $validated['body'],
            $request->user()->id,
            true
        );

        return response()->json(['message' => 'Message sent.', 'reply_id' => $reply->id]);
    }

    /** Running a chat needs the same ability as answering its ticket. */
    protected function authorizeChat(ChatSession $session): void
    {
        if ($session->ticket) {
            $this->authorizeTicket('reply', $session->ticket);
        }
    }

    /** The ticket ability a chat message needs: a note's or a reply's. */
    protected function messageAbility(Request $request): string
    {
        return $request->boolean('is_internal_note') ? 'addNote' : 'reply';
    }

    /**
     * Update the typing indicator for the agent.
     */
    public function typing(ChatSession $session, Request $request): JsonResponse
    {
        $this->authorizeChat($session);
        $this->chatSessionService->updateTyping($session, true, $request->user()?->name);

        return response()->json(['message' => 'Typing updated.']);
    }
}

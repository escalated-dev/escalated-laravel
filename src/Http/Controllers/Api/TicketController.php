<?php

namespace Escalated\Laravel\Http\Controllers\Api;

use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events\TicketCustomActionTriggered;
use Escalated\Laravel\Http\Resources\TicketCollectionResource;
use Escalated\Laravel\Http\Resources\TicketResource;
use Escalated\Laravel\Http\Resources\TicketSubjectResource;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AgentTicketCreator;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\MacroService;
use Escalated\Laravel\Services\TicketActionRegistry;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\RoutePermissions;
use Escalated\Laravel\Support\TicketAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    public function __construct(
        protected TicketService $ticketService,
        protected AssignmentService $assignmentService,
        protected TicketActionRegistry $ticketActions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(TicketAccounts::filterRules());
        Gate::forUser($request->user())->authorize('viewAny', Ticket::class);
        $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'updated_since' => ['nullable', 'date'],
            'open' => ['nullable', 'boolean'],
        ]);

        $filters = $request->only(['updated_since', 'status', 'priority', 'ticket_type', 'assigned_to', 'unassigned', 'department_id', 'account_type', 'account_id', 'search', 'sla_breached', 'tag_ids', 'sort_by', 'sort_dir', 'per_page', 'following', 'open']);
        $filters['per_page'] = min((int) ($filters['per_page'] ?? 15), 100);

        $tickets = $this->ticketService->list(
            $filters,
            $request->has('following') ? $request->user() : null,
        );

        return response()->json([
            'data' => TicketCollectionResource::collection($tickets),
            'meta' => [
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'per_page' => $tickets->perPage(),
                'total' => $tickets->total(),
            ],
        ]);
    }

    public function show(Ticket $ticket): JsonResponse
    {
        $this->authorizeTicket('view', $ticket);
        $ticket->load([
            'replies' => fn ($q) => $q->with('author', 'attachments')->latest(),
            'attachments', 'tags', 'department', 'requester', 'assignee',
            'slaPolicy', 'activities' => fn ($q) => $q->with('causer')->latest()->take(20),
            'satisfactionRating', 'pinnedNotes.author', 'contact',
        ]);
        TicketSubjectResource::loadFor($ticket);

        return response()->json(['data' => new TicketResource($ticket)]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::forUser($request->user())->authorize('create', Ticket::class);
        $validated = $request->validate(AgentTicketCreator::rules());
        $advanced = array_intersect(['requester', 'metadata', 'subjects', 'external_reference'], array_keys($validated)) !== [];
        $ticket = $advanced
            ? AgentTicketCreator::assertSupported()->createAgentTicket($request->user(), $validated)
            : $this->ticketService->create($request->user(), $validated);
        $relations = ['requester', 'assignee', 'department', 'tags'];
        if (config('escalated.mode', 'self-hosted') === 'self-hosted') {
            $relations[] = 'contact';
            TicketSubjectResource::loadFor($ticket);
        }

        return response()->json([
            'data' => new TicketResource($ticket->load($relations)),
            'message' => 'Ticket created.',
        ], 201);
    }

    public function reply(Ticket $ticket, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:65535',
            'is_internal_note' => 'sometimes|boolean',
        ]);

        $isNote = $validated['is_internal_note'] ?? false;
        $this->authorizeTicket($isNote ? 'addNote' : 'reply', $ticket);

        if ($isNote) {
            $reply = $this->ticketService->addNote($ticket, $request->user(), $validated['body']);
        } else {
            $reply = $this->ticketService->reply($ticket, $request->user(), $validated['body']);
        }

        return response()->json([
            'data' => [
                'id' => $reply->id,
                'body' => $reply->body,
                'is_internal_note' => $reply->is_internal_note,
                'author' => ['id' => $request->user()->getKey(), 'name' => $request->user()->name],
                'created_at' => $reply->created_at->toIso8601String(),
            ],
            'message' => $isNote ? 'Note added.' : 'Reply sent.',
        ], 201);
    }

    public function status(Ticket $ticket, Request $request): JsonResponse
    {
        $this->authorizeTicket('update', $ticket);
        $validStatuses = array_column(TicketStatus::cases(), 'value');

        $validated = $request->validate([
            'status' => 'required|string|in:'.implode(',', $validStatuses),
        ]);

        $target = TicketStatus::from($validated['status']);

        // Setting the status a ticket already has is a no-op, not a transition.
        if ($ticket->status !== $target) {
            if (in_array($target->value, RoutePermissions::CLOSING_STATUSES, true)) {
                $this->authorizeTicket('close', $ticket);
            }

            // Checked up front against the install's transition table, so an
            // exception from a listener, webhook or workflow fired after a
            // valid change is never reported as a refused transition.
            if (! $ticket->status->canTransitionTo($target)) {
                $message = "Cannot change status from {$ticket->status->value} to {$target->value}.";

                throw ValidationException::withMessages(['status' => [$message]]);
            }

            $this->ticketService->changeStatus($ticket, $target, $request->user());
        }

        return response()->json(['message' => 'Status updated.', 'status' => $validated['status']]);
    }

    public function priority(Ticket $ticket, Request $request): JsonResponse
    {
        $this->authorizeTicket('update', $ticket);
        $validated = $request->validate([
            'priority' => 'required|string|in:low,medium,high,urgent,critical',
        ]);

        $this->ticketService->changePriority($ticket, TicketPriority::from($validated['priority']), $request->user());

        return response()->json(['message' => 'Priority updated.', 'priority' => $validated['priority']]);
    }

    public function assign(Ticket $ticket, Request $request): JsonResponse
    {
        $this->authorizeTicket('assign', $ticket);
        $userModel = Escalated::newUserModel();

        $validated = $request->validate([
            // Accept both integer and string/UUID host-app user keys, validated
            // against the host's actual user table + key column.
            'agent_id' => ['required', Rule::exists($userModel::class, $userModel->getKeyName())],
        ]);

        $this->assignmentService->assign($ticket, $validated['agent_id'], $request->user());

        return response()->json(['message' => 'Ticket assigned.']);
    }

    public function follow(Ticket $ticket, Request $request): JsonResponse
    {
        $this->authorizeTicket('view', $ticket);
        $userId = $request->user()->getKey();

        if ($ticket->isFollowedBy($userId)) {
            $ticket->unfollow($userId);

            return response()->json(['message' => 'Unfollowed ticket.', 'following' => false]);
        }

        $ticket->follow($userId);

        return response()->json(['message' => 'Following ticket.', 'following' => true]);
    }

    public function applyMacro(Ticket $ticket, Request $request, MacroService $macroService): JsonResponse
    {
        $this->authorizeTicket('update', $ticket);
        $validated = $request->validate([
            // Unknown, or neither shared nor the caller's: findOrFail gives the same 404 either way.
            'macro_id' => ['required', 'integer'],
        ]);

        $macro = Macro::forAgent($request->user()->getKey())->findOrFail($validated['macro_id']);
        $macroService->apply($macro, $ticket, $request->user());

        return response()->json(['message' => "Macro \"{$macro->name}\" applied."]);
    }

    public function customAction(Ticket $ticket, string $action, Request $request): JsonResponse
    {
        $this->authorizeTicket('update', $ticket);
        $validated = $request->validate([
            'payload' => 'sometimes|array',
        ]);

        $ticketAction = $this->ticketActions->find($action);

        abort_unless($ticketAction, 404);
        abort_unless($ticketAction->visible($ticket, $request->user()), 404);
        abort_unless($ticketAction->enabled($ticket, $request->user()), 403);

        TicketCustomActionTriggered::dispatch(
            $ticket,
            $ticketAction->key(),
            $request->user(),
            $validated['payload'] ?? [],
            $ticketAction->metadata($ticket, $request->user()),
        );

        return response()->json([
            'message' => __('escalated::messages.ticket.custom_action_dispatched'),
            'action' => $ticketAction->key(),
        ]);
    }

    public function tags(Ticket $ticket, Request $request): JsonResponse
    {
        $this->authorizeTicket('update', $ticket);
        $validated = $request->validate([
            'tag_ids' => 'required|array',
            'tag_ids.*' => ['integer', Rule::exists(Tag::class, 'id')],
        ]);

        $newTagIds = collect($validated['tag_ids'])->map(fn ($id) => (int) $id);
        $currentTagIds = $ticket->tags()->pluck('id');

        $toAdd = $newTagIds->diff($currentTagIds)->values()->all();
        $toRemove = $currentTagIds->diff($newTagIds)->values()->all();

        if ($toAdd) {
            $this->ticketService->addTags($ticket, $toAdd, $request->user());
        }
        if ($toRemove) {
            $this->ticketService->removeTags($ticket, $toRemove, $request->user());
        }

        return response()->json(['message' => 'Tags updated.']);
    }

    public function destroy(Ticket $ticket): JsonResponse
    {
        $this->authorizeTicket('delete', $ticket);
        $ticket->delete();

        return response()->json(['message' => 'Ticket deleted.']);
    }

    private function authorizeTicket(string $ability, Ticket $ticket): void
    {
        Gate::forUser(request()->user())->authorize($ability, $ticket);
    }
}

<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Controllers\Concerns\AuthorizesTickets;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Http\Requests\AssignTicketRequest;
use Escalated\Laravel\Http\Requests\ChangePriorityRequest;
use Escalated\Laravel\Http\Requests\ChangeStatusRequest;
use Escalated\Laravel\Http\Requests\ReplyToTicketRequest;
use Escalated\Laravel\Http\Requests\SnoozeTicketRequest;
use Escalated\Laravel\Http\Requests\UpdateTagsRequest;
use Escalated\Laravel\Http\Resources\TicketSubjectResource;
use Escalated\Laravel\Models\CannedResponse;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Macro;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\SavedView;
use Escalated\Laravel\Models\Tag;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\MacroService;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\AssignableAgents;
use Escalated\Laravel\Support\TicketAccounts;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

class TicketController extends Controller
{
    use AuthorizesTickets;

    public function __construct(
        protected TicketService $ticketService,
        protected AssignmentService $assignmentService,
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(Request $request): mixed
    {
        Gate::forUser($request->user())->authorize('viewAny', Ticket::class);
        $request->validate(TicketAccounts::filterRules());
        $tickets = $this->ticketService->list(
            $request->only(['status', 'priority', 'ticket_type', 'assigned_to', 'unassigned', 'department_id', 'account_type', 'account_id', 'search', 'sla_breached', 'tag_ids', 'sort_by', 'sort_dir', 'per_page', 'following', 'snoozed']),
            $request->has('following') ? $request->user() : null,
        );

        return $this->renderer->render('Escalated/Admin/Tickets/Index', [
            'tickets' => $tickets,
            'filters' => $request->all(),
            'departments' => Department::active()->get(['id', 'name']),
            'tags' => Tag::all(['id', 'name', 'color']),
            'agents' => $this->getAgents(),
            'savedViews' => SavedView::forUser($request->user()->getKey())->orderBy('position')->get(),
        ]);
    }

    public function show(Ticket $ticket, Request $request): mixed
    {
        $this->authorizeTicket('view', $ticket);
        $ticket->load([
            'replies' => fn ($q) => $q->with('author', 'attachments')->latest(),
            'attachments', 'tags', 'department', 'requester', 'assignee',
            'slaPolicy', 'activities' => fn ($q) => $q->with('causer')->latest()->take(20),
            'satisfactionRating', 'pinnedNotes.author', 'chatSession',
            'linksAsParent.childTicket', 'linksAsChild.parentTicket',
        ]);
        $this->hideUnviewableLinks($ticket);
        // The Related card reads ticket.subjects in the API resource's shape.
        // The links stay models, so host code (ticket actions) can read them.
        TicketSubjectResource::presentOn($ticket, $request);

        $ticket->append(['chat_session_id', 'chat_started_at', 'chat_messages', 'requester_ticket_count', 'related_tickets']);

        return $this->renderer->render('Escalated/Admin/Tickets/Show', [
            'ticket' => $ticket,
            'departments' => Department::active()->get(['id', 'name']),
            'tags' => Tag::all(['id', 'name', 'color']),
            'cannedResponses' => CannedResponse::forAgent($request->user()->getKey())->get(),
            'agents' => $this->getAgents($ticket),
            'macros' => Macro::forAgent($request->user()->getKey())->orderBy('order')->get(),
            'is_following' => $ticket->isFollowedBy($request->user()->getKey()),
            'followers_count' => $ticket->followers()->count(),
            'is_snoozed' => $ticket->is_snoozed,
        ]);
    }

    public function reply(Ticket $ticket, ReplyToTicketRequest $request): RedirectResponse
    {
        $this->authorizeTicket('reply', $ticket);
        $this->ticketService->reply($ticket, $request->user(), $request->validated('body'), $request->file('attachments', []));

        return back()->with('success', __('escalated::messages.ticket.reply_sent'));
    }

    public function note(Ticket $ticket, ReplyToTicketRequest $request): RedirectResponse
    {
        $this->authorizeTicket('addNote', $ticket);
        $this->ticketService->addNote($ticket, $request->user(), $request->validated('body'), $request->file('attachments', []));

        return back()->with('success', __('escalated::messages.ticket.note_added'));
    }

    public function assign(Ticket $ticket, AssignTicketRequest $request): RedirectResponse
    {
        $this->authorizeTicket('assign', $ticket);
        $this->assignmentService->assign($ticket, $request->validated('agent_id'), $request->user());

        return back()->with('success', __('escalated::messages.ticket.assigned'));
    }

    public function status(Ticket $ticket, ChangeStatusRequest $request): RedirectResponse
    {
        $status = TicketStatus::from($request->validated('status'));
        $this->authorizeStatus($ticket, $status);
        $this->ticketService->changeStatus($ticket, $status, $request->user());

        return back()->with('success', __('escalated::messages.ticket.status_updated'));
    }

    public function priority(Ticket $ticket, ChangePriorityRequest $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $this->ticketService->changePriority($ticket, TicketPriority::from($request->validated('priority')), $request->user());

        return back()->with('success', __('escalated::messages.ticket.priority_updated'));
    }

    public function tags(Ticket $ticket, UpdateTagsRequest $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $newTagIds = collect($request->validated('tag_ids'))->map(fn ($id) => (int) $id);
        $currentTagIds = $ticket->tags()->pluck('id');

        $toAdd = $newTagIds->diff($currentTagIds)->values()->all();
        $toRemove = $currentTagIds->diff($newTagIds)->values()->all();

        if ($toAdd) {
            $this->ticketService->addTags($ticket, $toAdd, $request->user());
        }
        if ($toRemove) {
            $this->ticketService->removeTags($ticket, $toRemove, $request->user());
        }

        return back()->with('success', __('escalated::messages.ticket.tags_updated'));
    }

    public function department(Ticket $ticket, Request $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $request->validate(['department_id' => 'required|integer']);

        $this->ticketService->changeDepartment($ticket, $request->integer('department_id'), $request->user());

        return back()->with('success', __('escalated::messages.ticket.department_updated'));
    }

    public function applyMacro(Ticket $ticket, Request $request, MacroService $macroService): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $request->validate(['macro_id' => 'required|integer']);

        $macro = Macro::forAgent($request->user()->getKey())->findOrFail($request->integer('macro_id'));
        $macroService->apply($macro, $ticket, $request->user());

        return back()->with('success', __('escalated::messages.ticket.macro_applied', ['name' => $macro->name]));
    }

    public function follow(Ticket $ticket, Request $request): RedirectResponse
    {
        $this->authorizeTicket('view', $ticket);
        $userId = $request->user()->getKey();

        if ($ticket->isFollowedBy($userId)) {
            $ticket->unfollow($userId);

            return back()->with('success', __('escalated::messages.ticket.unfollowed'));
        }

        $ticket->follow($userId);

        return back()->with('success', __('escalated::messages.ticket.following'));
    }

    public function presence(Ticket $ticket, Request $request): JsonResponse
    {
        Gate::forUser($request->user())->authorize('addNote', $ticket);
        $userId = $request->user()->getKey();
        $userName = $request->user()->name;
        $cacheKey = app(TenantContext::class)->cacheKey("escalated.presence.{$ticket->id}.{$userId}");

        Cache::put($cacheKey, ['id' => $userId, 'name' => $userName], 60);

        $viewers = [];

        foreach (Cache::get(app(TenantContext::class)->cacheKey("escalated.presence_list.{$ticket->id}"), []) as $uid) {
            if ($uid !== $userId && Cache::has(app(TenantContext::class)->cacheKey("escalated.presence.{$ticket->id}.{$uid}"))) {
                $viewers[] = Cache::get(app(TenantContext::class)->cacheKey("escalated.presence.{$ticket->id}.{$uid}"));
            }
        }

        $activeIds = Cache::get(app(TenantContext::class)->cacheKey("escalated.presence_list.{$ticket->id}"), []);
        if (! in_array($userId, $activeIds)) {
            $activeIds[] = $userId;
        }
        Cache::put(app(TenantContext::class)->cacheKey("escalated.presence_list.{$ticket->id}"), $activeIds, 120);

        return response()->json(['viewers' => $viewers]);
    }

    public function split(Ticket $ticket, Request $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $request->validate([
            'reply_id' => 'required|integer',
            'subject' => 'nullable|string|max:255',
        ]);

        $reply = $ticket->replies()->findOrFail($request->integer('reply_id'));

        $data = [];
        if ($request->filled('subject')) {
            $data['subject'] = $request->input('subject');
        }

        $newTicket = $this->ticketService->splitTicket($ticket, $reply, $data);

        return redirect()
            ->route('escalated.admin.tickets.show', $newTicket)
            ->with('success', __('escalated::messages.ticket.split_created'));
    }

    public function pin(Ticket $ticket, Reply $reply, Request $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        abort_unless((string) $reply->ticket_id === (string) $ticket->getKey(), 404);

        if (! $reply->is_internal_note) {
            return back()->with('error', __('escalated::messages.ticket.only_internal_notes_pinned'));
        }

        $reply->update(['is_pinned' => ! $reply->is_pinned]);

        return back()->with('success', $reply->is_pinned ? 'Note pinned.' : 'Note unpinned.');
    }

    public function snooze(Ticket $ticket, SnoozeTicketRequest $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $until = Carbon::parse($request->validated('snoozed_until'));

        $this->ticketService->snoozeTicket($ticket, $until, $request->user());

        return back()->with('success', 'Ticket snoozed until '.$until->format('M j, Y g:ia').'.');
    }

    public function unsnooze(Ticket $ticket, Request $request): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $this->ticketService->unsnoozeTicket($ticket, $request->user());

        return back()->with('success', 'Ticket unsnoozed.');
    }

    /** The staff to offer as assignees: of one ticket, only those who can see it. */
    protected function getAgents(?Ticket $ticket = null): array
    {
        $staff = Escalated::userQuery()->get()->filter(function ($user) {
            return (method_exists($user, 'escalated_agent') && $user->escalated_agent())
                || (method_exists($user, 'escalated_admin') && $user->escalated_admin());
        });
        $staff = $ticket ? AssignableAgents::viewers($staff, $ticket) : CheckPermission::holders($staff, 'ticket.view');

        return $staff->map(fn ($user) => [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
        ])->values()->all();
    }
}

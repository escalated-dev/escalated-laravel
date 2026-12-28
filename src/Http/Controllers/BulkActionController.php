<?php

namespace Escalated\Laravel\Http\Controllers;

use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Http\Controllers\Concerns\AuthorizesTickets;
use Escalated\Laravel\Http\Requests\BulkActionRequest;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AssignmentService;
use Escalated\Laravel\Services\TicketReads;
use Escalated\Laravel\Services\TicketService;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Support\StaffAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;

class BulkActionController extends Controller
{
    use AuthorizesTickets;

    public function __construct(
        protected TicketService $ticketService,
        protected AssignmentService $assignmentService,
    ) {}

    public function __invoke(BulkActionRequest $request, TicketReads $reads): RedirectResponse
    {
        $ticketIds = $request->validated('ticket_ids');
        $action = $request->validated('action');
        $value = $request->validated('value');
        $causer = $request->user();
        $successCount = 0;

        $tickets = Ticket::whereIn('id', $ticketIds)->get();

        foreach ($tickets as $ticket) {
            try {
                match ($action) {
                    'status' => $this->authorizeStatus($ticket, TicketStatus::from($value)),
                    'assign' => $this->authorizeTicket('assign', $ticket),
                    'delete' => $this->authorizeTicket('delete', $ticket),
                    'mark_read', 'mark_unread' => $this->authorizeTicket('view', $ticket),
                    default => $this->authorizeTicket('update', $ticket),
                };
                match ($action) {
                    'status' => $this->ticketService->changeStatus($ticket, TicketStatus::from($value), $causer),
                    'priority' => $this->ticketService->changePriority($ticket, TicketPriority::from($value), $causer),
                    'assign' => $this->assignmentService->assign($ticket, $value, $causer),
                    'tags' => $this->ticketService->addTags($ticket, (array) $value, $causer),
                    'department' => $this->ticketService->changeDepartment($ticket, (int) $value, $causer),
                    'delete' => StaffAccess::isAdmin($causer) || EmbedConfig::hostAdmits($causer)
                        ? $ticket->delete()
                        : abort(403, 'Only admins can delete tickets'),
                    'mark_read' => $reads->markRead($causer, $ticket),
                    'mark_unread' => $reads->markUnread($causer, $ticket),
                };
                $successCount++;
            } catch (\Throwable) {
                // Skip tickets that fail (e.g. invalid status transitions, or
                // a change the ticket policy refuses)
            }
        }

        return back()->with('success', __('escalated::messages.bulk.updated', ['count' => $successCount]));
    }
}

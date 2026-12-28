<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Http\Controllers\Concerns\AuthorizesTickets;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\TicketLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class TicketLinkController extends Controller
{
    use AuthorizesTickets;

    /**
     * Get all links for a ticket.
     */
    public function index(Ticket $ticket): JsonResponse
    {
        $this->authorizeTicket('view', $ticket);
        // The policy sees whole tickets; the answer carries only these columns.
        $asParent = $this->viewableLinks(TicketLink::where('parent_ticket_id', $ticket->id)->with('childTicket')->get(), 'childTicket')
            ->load('childTicket:id,reference,subject,status,type');

        $asChild = $this->viewableLinks(TicketLink::where('child_ticket_id', $ticket->id)->with('parentTicket')->get(), 'parentTicket')
            ->load('parentTicket:id,reference,subject,status,type');

        $links = [];

        foreach ($asParent as $link) {
            $links[] = [
                'id' => $link->id,
                'link_type' => $link->link_type,
                'direction' => 'parent',
                'ticket' => $link->childTicket,
            ];
        }

        foreach ($asChild as $link) {
            $links[] = [
                'id' => $link->id,
                'link_type' => $link->link_type,
                'direction' => 'child',
                'ticket' => $link->parentTicket,
            ];
        }

        return response()->json(['links' => $links]);
    }

    /**
     * Create a link between two tickets.
     */
    public function store(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        $request->validate([
            'target_reference' => 'required|string',
            'link_type' => 'required|string|in:problem_incident,parent_child,related',
        ]);

        $target = Ticket::where('reference', $request->input('target_reference'))->firstOrFail();
        abort_unless($this->canViewTicket($target), 404);

        if ($target->id === $ticket->id) {
            return back()->with('error', 'Cannot link a ticket to itself.');
        }

        // Prevent duplicate links
        $exists = TicketLink::where(function ($q) use ($ticket, $target) {
            $q->where('parent_ticket_id', $ticket->id)->where('child_ticket_id', $target->id);
        })->orWhere(function ($q) use ($ticket, $target) {
            $q->where('parent_ticket_id', $target->id)->where('child_ticket_id', $ticket->id);
        })->where('link_type', $request->input('link_type'))->exists();

        if ($exists) {
            return back()->with('error', 'These tickets are already linked.');
        }

        TicketLink::create([
            'parent_ticket_id' => $ticket->id,
            'child_ticket_id' => $target->id,
            'link_type' => $request->input('link_type'),
        ]);

        return back()->with('success', 'Ticket linked successfully.');
    }

    /**
     * Remove a link.
     */
    public function destroy(Ticket $ticket, TicketLink $link): RedirectResponse
    {
        $this->authorizeTicket('update', $ticket);
        abort_unless(in_array((string) $ticket->getKey(), [(string) $link->parent_ticket_id, (string) $link->child_ticket_id], true), 404);
        $link->delete();

        return back()->with('success', 'Ticket link removed.');
    }
}

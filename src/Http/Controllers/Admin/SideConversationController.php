<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Http\Controllers\Concerns\AuthorizesTickets;
use Escalated\Laravel\Models\SideConversation;
use Escalated\Laravel\Models\SideConversationReply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\PageUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class SideConversationController extends Controller
{
    use AuthorizesTickets;

    /**
     * List all side conversations for a ticket.
     */
    public function index(Ticket $ticket): JsonResponse
    {
        $this->authorizeTicket('view', $ticket);
        $conversations = SideConversation::where('ticket_id', $ticket->id)
            ->with(['replies.author', 'creator'])
            ->latest()
            ->get();

        return response()->json(['conversations' => PageUsers::limit($conversations)]);
    }

    /**
     * Create a new side conversation.
     */
    public function store(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeTicket('reply', $ticket);
        $request->validate([
            'subject' => 'required|string|max:255',
            'channel' => 'required|string|in:internal,email',
            'body' => 'required|string',
        ]);

        $conversation = SideConversation::create([
            'ticket_id' => $ticket->id,
            'subject' => $request->input('subject'),
            'channel' => $request->input('channel'),
            'status' => 'open',
            'created_by' => $request->user()?->getKey(),
        ]);

        // Create the first reply
        SideConversationReply::create([
            'side_conversation_id' => $conversation->id,
            'body' => $request->input('body'),
            'author_id' => $request->user()?->getKey(),
        ]);

        return back()->with('success', 'Side conversation created.');
    }

    /**
     * Add a reply to a side conversation.
     */
    public function reply(Request $request, Ticket $ticket, SideConversation $sideConversation): RedirectResponse
    {
        $this->authorizeTicket('reply', $ticket);
        abort_unless((string) $sideConversation->ticket_id === (string) $ticket->getKey(), 404);
        $request->validate([
            'body' => 'required|string',
        ]);

        SideConversationReply::create([
            'side_conversation_id' => $sideConversation->id,
            'body' => $request->input('body'),
            'author_id' => $request->user()?->getKey(),
        ]);

        return back()->with('success', 'Reply added.');
    }

    /**
     * Close a side conversation.
     */
    public function close(Ticket $ticket, SideConversation $sideConversation): RedirectResponse
    {
        $this->authorizeTicket('reply', $ticket);
        abort_unless((string) $sideConversation->ticket_id === (string) $ticket->getKey(), 404);
        $sideConversation->update(['status' => 'closed']);

        return back()->with('success', 'Side conversation closed.');
    }
}

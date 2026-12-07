<?php

namespace Escalated\Laravel\Listeners;

use Escalated\Laravel\Events\ReplyCreated;
use Escalated\Laravel\Services\TicketReads;
use Escalated\Laravel\Support\ImportContext;

class RecordFirstResponse
{
    public function handle(ReplyCreated $event): void
    {
        if (ImportContext::isImporting()) {
            return;
        }

        $reply = $event->reply;
        $ticket = $reply->ticket;

        // Only a public reply written by an agent is a first response. A
        // reply with no author is the customer's own (a guest) or an
        // automatic one (workflow, automation), and neither counts.
        if ($ticket->first_response_at === null
            && ! $reply->is_internal_note
            && $reply->author_type !== null
            && $reply->author_id !== null
            && ! TicketReads::isCustomerSide($reply)
        ) {
            $ticket->update(['first_response_at' => now()]);
        }
    }
}

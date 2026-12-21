<?php

namespace Escalated\Laravel\Console\Commands;

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\OfflineBehavior;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\ChatRoutingRule;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Services\ChatSessionService;
use Escalated\Laravel\Services\CustomerPresenceTracker;
use Illuminate\Console\Command;

class CleanupAbandonedChatsCommand extends Command
{
    protected $signature = 'escalated:cleanup-abandoned-chats';

    protected $description = 'Handle waiting chat sessions with no agent after escalated.chat.abandoned_timeout_minutes';

    public function handle(ChatSessionService $chatSessionService, CustomerPresenceTracker $presence): int
    {
        $cutoff = now()->subMinutes($this->timeoutMinutes());
        $sessions = ChatSession::waiting()
            ->where('started_at', '<', $cutoff)
            ->whereNull('agent_id')
            ->get();

        $processed = 0;

        foreach ($sessions as $session) {
            $rule = ChatRoutingRule::active()
                ->where(function ($q) use ($session) {
                    $q->where('department_id', $session->ticket->department_id)
                        ->orWhereNull('department_id');
                })
                ->ordered()
                ->first();

            $behavior = $rule?->offline_behavior ?? OfflineBehavior::TicketFallback;

            // A queued chat waits only while the visitor is still there: the
            // widget records them as seen while it polls. Once they have left,
            // it becomes a ticket so replies reach them by email.
            if ($behavior === OfflineBehavior::Queue) {
                $lastSeen = $presence->lastSeen($session->ticket);
                if ($lastSeen !== null && $lastSeen->greaterThanOrEqualTo($cutoff)) {
                    continue;
                }
                $behavior = OfflineBehavior::TicketFallback;
            }

            match ($behavior) {
                OfflineBehavior::TicketFallback => $this->convertToTicket($session),
                default => $chatSessionService->endChat($session, 'system'),
            };

            $processed++;
        }

        $this->info("Processed {$processed} abandoned chat session(s).");

        return self::SUCCESS;
    }

    /**
     * Ends the chat and leaves an open ticket. Leaving Live sends the
     * new-ticket email the chat muted (see Ticket::booted).
     */
    protected function convertToTicket(ChatSession $session): void
    {
        $session->update([
            'status' => ChatSessionStatus::Ended,
            'ended_at' => now(),
        ]);

        $session->ticket->update([
            'status' => TicketStatus::Open,
        ]);
    }

    private function timeoutMinutes(): int
    {
        return max(1, (int) config('escalated.chat.abandoned_timeout_minutes', 10));
    }
}

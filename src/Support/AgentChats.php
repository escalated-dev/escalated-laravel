<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Policies\TicketPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The live chats an agent sees in the agent panel: their own active chats and
 * the chats waiting in the queue. Shared with every agent page as
 * `escalated.active_chats` / `escalated.chat_queue` while live chat is on, and
 * answered by the agent chat routes (escalated.agent.chat.active / .queue).
 * Leaves out tickets the host's policy keeps from the agent.
 */
final class AgentChats
{
    public const LIMIT = 25;

    /** @return list<array<string, mixed>> */
    public static function active(mixed $agent, int $limit = self::LIMIT): array
    {
        return self::visible($agent, ChatSession::active()->forAgent($agent->getAuthIdentifier())->latest('started_at')->latest('id'), $limit);
    }

    /** @return list<array<string, mixed>> */
    public static function waiting(mixed $agent, int $limit = self::LIMIT): array
    {
        return self::visible($agent, ChatSession::waiting()->oldest('started_at')->oldest('id'), $limit);
    }

    /**
     * The first chats of the query the agent may see, among the first thousand.
     * The ids are read once, so a chat accepted meanwhile cannot shift the batches.
     *
     * @return list<array<string, mixed>>
     */
    private static function visible(mixed $agent, Builder $sessions, int $limit): array
    {
        $ids = (clone $sessions)->whereHas('ticket')->limit(1000)->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }

        return TicketVisibility::forMany($agent, fn () => $ids->lazy()
            ->chunk(max($limit, 1))
            ->flatMap(fn ($batch) => (clone $sessions)->whereKey($batch->values()->all())
                ->with('ticket')
                ->get())
            ->filter(fn (ChatSession $session) => $session->ticket && TicketPolicy::viewableByStaff($agent, $session->ticket))
            ->take($limit)
            ->pipe(fn ($chats) => ChatSession::query()->getModel()->newCollection($chats->values()->all()))
            ->loadMissing(['ticket.latestReply', 'ticket.department', 'ticket.requester'])
            ->toBase()
            ->map(fn (ChatSession $session) => self::present($session))
            ->all());
    }

    /** @return array<string, mixed> */
    public static function present(ChatSession $session): array
    {
        $ticket = $session->ticket;
        $last = $ticket?->latestReply;
        $requester = $ticket?->requester_id !== null ? $ticket?->requester : null;

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'agent_id' => $session->agent_id,
            'ticket_id' => $ticket?->id,
            'ticket_reference' => $ticket?->reference,
            'subject' => $ticket?->subject,
            'customer_name' => $ticket?->guest_name ?? $requester?->name,
            'customer_email' => $ticket?->guest_email ?? $requester?->email,
            'department' => $ticket?->department ? ['id' => $ticket->department->id, 'name' => $ticket->department->name] : null,
            'first_message' => $ticket?->description !== null ? Str::limit((string) $ticket->description, 200) : null,
            'last_message' => $last ? Str::limit(strip_tags((string) $last->body), 200) : null,
            'last_message_at' => $last?->created_at?->toIso8601String(),
            'started_at' => $session->started_at?->toIso8601String(),
            'created_at' => ($session->started_at ?? $session->created_at)?->toIso8601String(),
        ];
    }
}

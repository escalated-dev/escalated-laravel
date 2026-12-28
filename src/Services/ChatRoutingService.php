<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Enums\RoutingStrategy;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events\TicketUpdated;
use Escalated\Laravel\Exceptions\InvalidAssigneeException;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\ChatRoutingRule;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Scopes\TicketChildVisibilityScope;
use Escalated\Laravel\Models\Scopes\TicketVisibilityScope;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\StaffDirectory;
use Illuminate\Database\Eloquent\Model;

class ChatRoutingService
{
    /**
     * Find an online staff member under the chat limit, optionally by a
     * department's routing rule. With a ticket, only one who can see it.
     */
    public function findAvailableAgent(?int $departmentId = null, ?Ticket $ticket = null): ?Model
    {
        $rule = $this->getRoutingRule($departmentId);
        $maxConcurrent = $rule?->max_concurrent_per_agent ?? 5;
        $strategy = $rule?->routing_strategy ?? RoutingStrategy::RoundRobin;

        if ($strategy === RoutingStrategy::ManualQueue) {
            return null;
        }

        $chats = [];
        foreach (AgentProfile::where('chat_status', ChatStatus::Online->value)->pluck('user_id') as $agentId) {
            $count = $this->getAgentChatCount($agentId);
            if ($count < $maxConcurrent) {
                $chats[$agentId] = $count;
            }
        }

        if ($chats === []) {
            return null;
        }

        // In the strategy's order, take the first who may have the chat.
        foreach ($this->rankAgents($strategy, $chats) as $agentId) {
            $agent = Escalated::findUser($agentId);

            if ($agent && ($ticket ? app(AssignmentService::class)->canTake($agent, $ticket) : StaffDirectory::includes($agent))) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * Evaluate routing rules and assign an agent if possible. The chat stays
     * waiting when nobody may take it.
     */
    public function evaluateRouting(ChatSession $session): void
    {
        if ($this->route($session)) {
            TicketUpdated::dispatch($session->ticket);
        }
    }

    /**
     * evaluateRouting() without announcing the ticket, for a caller that does.
     * Returns whether the ticket got another agent.
     */
    public function route(ChatSession $session): bool
    {
        $changed = false;

        try {
            // The agent is picked for the ticket as stored now, and both stay
            // locked until the chat is theirs.
            $ticket = Escalated::db()->transaction(function () use ($session, &$changed) {
                $changed = false;
                [$ticket, $current] = $session->lockWithTicket();
                if (! $ticket || $current?->status !== ChatSessionStatus::Waiting) {
                    return null;
                }

                $agent = $this->findAvailableAgent($ticket->department_id, $ticket);
                if (! $agent) {
                    return null;
                }

                $ticket->fill(['assigned_to' => $agent->getKey()]);
                $changed = $ticket->isDirty();
                if (! Ticket::withoutUpdatedEvent(fn () => $ticket->save()) || ! $current->claim($agent->getKey())) {
                    throw new InvalidAssigneeException('The chat could not be given to this agent.');
                }

                return $ticket;
            }, 3);
        } catch (InvalidAssigneeException) {
            // Refused by a model observer.
            return false;
        }

        if ($ticket) {
            $session->refresh();
            // The signed-in agent may not see a ticket they just moved.
            $session->setRelation('ticket', $ticket);
        }

        return $changed;
    }

    /**
     * Get the active routing rule for a department (or the global default).
     */
    public function getRoutingRule(?int $departmentId = null): ?ChatRoutingRule
    {
        if ($departmentId) {
            $rule = ChatRoutingRule::active()
                ->where('department_id', $departmentId)
                ->ordered()
                ->first();

            if ($rule) {
                return $rule;
            }
        }

        return ChatRoutingRule::active()
            ->whereNull('department_id')
            ->ordered()
            ->first();
    }

    /**
     * Get the queue position for a waiting chat session.
     */
    public function getQueuePosition(ChatSession $session): int
    {
        return ChatSession::waiting()
            ->where('started_at', '<', $session->started_at)
            ->count() + 1;
    }

    /**
     * Get the number of active chat sessions for a specific agent, including
     * chats the signed-in user may not see but not those of deleted tickets.
     */
    public function getAgentChatCount(int|string $agentId): int
    {
        return ChatSession::withoutGlobalScope(TicketChildVisibilityScope::class)
            ->whereHas('ticket', fn ($query) => $query->withoutGlobalScope(TicketVisibilityScope::class))
            ->active()->forAgent($agentId)->count();
    }

    /**
     * The agents in the order the strategy offers them the chat.
     *
     * @param  array<int|string, int>  $chats  agent id => active chats
     * @return list<int|string>
     */
    protected function rankAgents(RoutingStrategy $strategy, array $chats): array
    {
        if ($strategy === RoutingStrategy::LeastBusy) {
            asort($chats);

            return array_keys($chats);
        }

        $agentIds = array_keys($chats);

        if ($strategy === RoutingStrategy::AutoAssign) {
            sort($agentIds);

            return $agentIds;
        }

        // Round robin: agents who never had a chat, then the one whose last
        // chat is the longest ago.
        $lastAssigned = ChatSession::withoutGlobalScope(TicketChildVisibilityScope::class)
            ->whereIn('agent_id', $agentIds)
            ->orderByDesc('created_at')
            ->pluck('agent_id')
            ->unique()
            ->values()
            ->all();

        return [...array_diff($agentIds, $lastAssigned), ...array_reverse($lastAssigned)];
    }
}

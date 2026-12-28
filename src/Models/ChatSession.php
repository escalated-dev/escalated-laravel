<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Database\Factories\ChatSessionFactory;
use Escalated\Laravel\Enums\ChatSessionStatus;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatSession extends Model
{
    use HasFactory, UsesEscalatedConnection;

    protected $guarded = ['id'];

    protected $hidden = ['customer_session_id'];

    protected static function booted(): void
    {
        static::addGlobalScope(new Scopes\TicketChildVisibilityScope);
    }

    public function getTable(): string
    {
        return Escalated::table('chat_sessions');
    }

    protected function casts(): array
    {
        return [
            'status' => ChatSessionStatus::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'customer_typing_at' => 'datetime',
            'agent_typing_at' => 'datetime',
            'metadata' => 'array',
            'rating' => 'integer',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Escalated::userModel(), 'agent_id');
    }

    // Scopes

    public function scopeWaiting($query)
    {
        return $query->where('status', ChatSessionStatus::Waiting->value);
    }

    public function scopeActive($query)
    {
        return $query->where('status', ChatSessionStatus::Active->value);
    }

    public function scopeEnded($query)
    {
        return $query->where('status', ChatSessionStatus::Ended->value);
    }

    public function scopeForAgent($query, int|string $agentId)
    {
        return $query->where('agent_id', $agentId);
    }

    /**
     * Give the chat to an agent if it is still waiting. The row is locked for
     * the check and the save, so only one of two agents can get it. Also false
     * when a model observer refuses the save.
     */
    public function claim(int|string $agentId): bool
    {
        $claimed = $this->getConnection()->transaction(function () use ($agentId) {
            $current = $this->newQueryWithoutScopes()->waiting()->lockForUpdate()->find($this->getKey());

            return $current !== null && $current->update([
                'agent_id' => $agentId,
                'status' => ChatSessionStatus::Active,
            ]);
        }, 3);
        $this->refresh();

        return $claimed;
    }

    /**
     * The chat's ticket and the chat as stored now, locked until the
     * transaction ends, always in this order.
     *
     * @return array{0: ?Ticket, 1: ?ChatSession}
     */
    public function lockWithTicket(): array
    {
        return [
            $this->storedTicket(lock: true),
            static::withoutGlobalScope(Scopes\TicketChildVisibilityScope::class)->lockForUpdate()->find($this->getKey()),
        ];
    }

    /** The chat's ticket as stored now, whether or not the signed-in user may see it. */
    public function storedTicket(bool $lock = false): ?Ticket
    {
        return Ticket::withoutGlobalScope(Scopes\TicketVisibilityScope::class)
            ->useWritePdo()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->find($this->ticket_id);
    }

    protected static function newFactory(): ChatSessionFactory
    {
        return ChatSessionFactory::new();
    }
}

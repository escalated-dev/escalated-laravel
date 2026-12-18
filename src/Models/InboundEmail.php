<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboundEmail extends Model
{
    use UsesEscalatedConnection;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('inbound_emails');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function reply(): BelongsTo
    {
        return $this->belongsTo(Reply::class, 'reply_id');
    }

    // Scopes

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeProcessed($query)
    {
        return $query->where('status', 'processed');
    }

    public function scopeFailed($query)
    {
        return $query->where('status', 'failed');
    }

    public function scopeSpam($query)
    {
        return $query->where('status', 'spam');
    }

    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    public function scopeForAdapter($query, string $adapter)
    {
        return $query->where('adapter', $adapter);
    }

    // Helpers

    public function markProcessed(?int $ticketId = null, ?int $replyId = null): void
    {
        $this->update([
            'status' => 'processed',
            'ticket_id' => $ticketId ?? $this->ticket_id,
            'reply_id' => $replyId ?? $this->reply_id,
            'processed_at' => now(),
        ]);
    }

    public function markFailed(string $errorMessage): void
    {
        $this->update([
            'status' => 'failed',
            'error_message' => $errorMessage,
            'processed_at' => now(),
        ]);
    }

    public function markSpam(): void
    {
        $this->update([
            'status' => 'spam',
            'processed_at' => now(),
        ]);
    }

    /**
     * Record a message that was received but deliberately not acted on,
     * such as an out-of-office auto-reply.
     */
    public function markIgnored(): void
    {
        $this->update([
            'status' => 'ignored',
            'processed_at' => now(),
        ]);
    }

    /**
     * Record a message that was refused on purpose, such as an agent's
     * emailed reply that failed a check. The reason code is kept in
     * error_message.
     */
    public function markRejected(string $reason, ?int $ticketId = null): void
    {
        $this->update([
            'status' => 'rejected',
            'error_message' => $reason,
            'ticket_id' => $ticketId ?? $this->ticket_id,
            'processed_at' => now(),
        ]);
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isIgnored(): bool
    {
        return $this->status === 'ignored';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isProcessed(): bool
    {
        return $this->status === 'processed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }
}

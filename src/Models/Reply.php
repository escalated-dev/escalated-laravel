<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Database\Factories\ReplyFactory;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Events\InternalNoteAdded;
use Escalated\Laravel\Events\ReplyCreated;
use Escalated\Laravel\Services\TicketReads;
use Escalated\Laravel\Support\ReplySource;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Reply extends Model
{
    use HasFactory, SoftDeletes, UsesEscalatedConnection;

    protected $guarded = ['id'];

    public bool $deferCreatedEvent = false;

    protected static function booted()
    {
        parent::booted();

        static::creating(function ($reply) {
            if ($source = ReplySource::take()) {
                $reply->metadata = array_merge((array) ($reply->metadata ?? []), ['source' => $source]);
            }
        });

        static::created(function ($reply) {
            TicketReads::replyCreated($reply);

            if ($reply->deferCreatedEvent) {
                return;
            }
            if ($reply->is_internal_note) {
                InternalNoteAdded::dispatch($reply);
            } else {
                ReplyCreated::dispatch($reply);
            }
        });
    }

    public function dispatchCreatedAfterCommit(): void
    {
        $tenant = app(TenantContext::class)->enabled() ? (string) $this->tenant_id : null;
        $id = $this->getKey();
        $connection = $this->getConnectionName();
        $this->getConnection()->afterCommit(static function () use ($tenant, $id, $connection) {
            $dispatch = static function () use ($id, $connection) {
                if ($reply = static::on($connection)->find($id)) {
                    $reply->is_internal_note ? InternalNoteAdded::dispatch($reply) : ReplyCreated::dispatch($reply);
                }
            };
            $tenant !== null ? app(TenantContext::class)->run($tenant, $dispatch) : $dispatch();
        });
    }

    protected function casts(): array
    {
        return [
            'is_internal_note' => 'boolean',
            'is_pinned' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function scopePinned($query)
    {
        return $query->where('is_pinned', true);
    }

    public function getTable(): string
    {
        return Escalated::table('replies');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function author(): MorphTo
    {
        return $this->morphTo();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(Mention::class, 'reply_id');
    }

    protected static function newFactory(): ReplyFactory
    {
        return ReplyFactory::new();
    }
}

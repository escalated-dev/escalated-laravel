<?php

namespace Escalated\Laravel\Events;

use Escalated\Laravel\Events\Concerns\BroadcastsWhenEnabled;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Tenancy\TenantBroadcast;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ReplyCreated implements ShouldBroadcastNow
{
    use BroadcastsWhenEnabled, Dispatchable, SerializesModels;

    public function __construct(public Reply $reply) {}

    public function broadcastWhen(): bool
    {
        return static::broadcastingEnabled() && ! $this->reply->is_internal_note;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(TenantBroadcast::channel('tickets.'.$this->reply->ticket_id, $this->reply)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'reply.created';
    }

    public function broadcastWith(): array
    {
        // The author is a polymorphic Ticketable (author_type/author_id), not a
        // `user` — read it from the `author` relation. Prefer the Ticketable
        // display name so both Users and Contacts resolve, falling back to a
        // plain `name` attribute.
        $author = $this->reply->author;
        $authorName = $author?->ticketable_name ?? $author?->name;

        // The requester can join the ticket's channel, so only their own id is
        // sent. Staff are named without theirs.
        $authorId = $this->reply->ticket?->isRequesterIdentity($this->reply->author_type, $this->reply->author_id)
            ? $author?->getKey()
            : null;

        return [
            'reply_id' => $this->reply->id,
            'ticket_id' => $this->reply->ticket_id,
            'body' => $this->reply->body,
            'is_internal_note' => (bool) $this->reply->is_internal_note,
            'author_id' => $authorId,
            'author_name' => $authorName,
            // Nested shape mirrors ReplyResource so a real-time consumer can
            // render reply.author.name without a server round-trip.
            'author' => $author ? [
                'id' => $authorId,
                'name' => $authorName,
            ] : null,
            'created_at' => $this->reply->created_at?->toISOString(),
        ];
    }
}

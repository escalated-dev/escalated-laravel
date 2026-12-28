<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\Attachment;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\TicketReads;

/**
 * Allow-listed ticket fields for requester-facing views (guest web page,
 * authenticated customer web page, mobile API). Serializing the Ticket model directly would carry every
 * column and loaded relation — metadata, external_reference,
 * chat_metadata, assignee and author user records — to the requester.
 *
 * Staff are shown by display name only; the requester sees their own
 * name and email.
 */
class CustomerTicketPayload
{
    /**
     * Props for the `Escalated/Guest/Show` page.
     */
    public static function guestWeb(Ticket $ticket): array
    {
        $rating = $ticket->relationLoaded('satisfactionRating') ? $ticket->satisfactionRating : null;

        return [
            'reference' => $ticket->reference,
            'subject' => $ticket->subject,
            'description' => $ticket->description ?? '',
            'status' => $ticket->status->value,
            'priority' => $ticket->priority->value,
            'channel' => $ticket->channel?->value,
            'department' => $ticket->department ? ['name' => $ticket->department->name] : null,
            'attachments' => $ticket->relationLoaded('attachments')
                ? $ticket->attachments->map(fn (Attachment $attachment) => self::attachment($attachment))->values()->all()
                : [],
            'replies' => $ticket->relationLoaded('replies')
                ? $ticket->replies
                    ->reject(fn (Reply $reply) => (bool) $reply->is_internal_note)
                    ->map(fn (Reply $reply) => [
                        'id' => $reply->id,
                        'body' => $reply->body,
                        'is_internal_note' => false,
                        'is_pinned' => (bool) ($reply->is_pinned ?? false),
                        'author' => ['name' => self::replyAuthor($ticket, $reply)['name']],
                        'attachments' => $reply->relationLoaded('attachments')
                            ? $reply->attachments->map(fn (Attachment $attachment) => self::attachment($attachment))->values()->all()
                            : [],
                        'created_at' => $reply->created_at?->toIso8601String(),
                    ])->values()->all()
                : [],
            'satisfaction_rating' => $rating ? ['rating' => $rating->rating, 'comment' => $rating->comment] : null,
            'guest_access_expires_at' => $ticket->guest_access_expires_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'closed_at' => $ticket->closed_at?->toIso8601String(),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Props for the authenticated `Escalated/Customer/Show` page. Same
     * allow-list as the guest page, minus the guest-link expiry.
     */
    public static function customerWeb(Ticket $ticket): array
    {
        $payload = self::guestWeb($ticket);
        unset($payload['guest_access_expires_at']);

        return $payload;
    }

    /**
     * One row of the `Escalated/Customer/Index` ticket list: the columns the
     * shared TicketList component can show. Relations are used only when the
     * driver loaded them: a hosted ticket's id means nothing in the local
     * tables, so loading them here would find another ticket's rows.
     */
    public static function listItem(Ticket $ticket): array
    {
        $requester = self::requester($ticket);
        $assignee = $ticket->relationLoaded('assignee') ? self::assignee($ticket) : null;
        $department = $ticket->relationLoaded('department') ? $ticket->department : null;
        $tags = $ticket->relationLoaded('tags') ? $ticket->tags : collect();
        $lastReply = $ticket->relationLoaded('latestReply') ? $ticket->latestReply : null;

        return [
            'id' => $ticket->id,
            'reference' => $ticket->reference,
            'subject' => $ticket->subject,
            'status' => $ticket->status?->value,
            'priority' => $ticket->priority?->value,
            'ticket_type' => $ticket->ticket_type,
            'requester_name' => $requester['name'],
            'requester_email' => $requester['email'],
            'assignee' => $assignee ? ['name' => $assignee['name']] : null,
            'department' => $department ? ['name' => $department->name] : null,
            'tags' => $tags->map(fn ($tag) => ['id' => $tag->id, 'name' => $tag->name])->values()->all(),
            'last_reply_at' => $lastReply?->created_at?->toIso8601String(),
            'last_reply_author' => $lastReply ? (self::replyAuthor($ticket, $lastReply)['name'] ?: null) : null,
            'created_at' => $ticket->created_at?->toIso8601String(),
            'first_response_due_at' => $ticket->first_response_due_at?->toIso8601String(),
            'resolution_due_at' => $ticket->resolution_due_at?->toIso8601String(),
            'sla_first_response_breached' => (bool) $ticket->sla_first_response_breached,
            'sla_resolution_breached' => (bool) $ticket->sla_resolution_breached,
        ];
    }

    /**
     * The requester as the requester sees themselves.
     *
     * @return array{name: string, email: string}
     */
    public static function requester(Ticket $ticket): array
    {
        if ($ticket->guest_email !== null && $ticket->guest_email !== '') {
            return ['name' => $ticket->guest_name ?? 'Guest', 'email' => $ticket->guest_email];
        }

        return ['name' => $ticket->requester_name, 'email' => $ticket->requester_email];
    }

    /**
     * A reply author as the requester may see them. The requester's own
     * replies keep their identity; anyone else (staff) is reduced to a
     * display name with no id or email.
     *
     * A reply without an author is a guest's, or one a workflow or the system
     * wrote, which its metadata marks. On a ticket with a signed-in requester
     * an unmarked one could be anybody's (an import, say), so its name is ''.
     *
     * @return array{id: int|string, name: string, email: string}
     */
    public static function replyAuthor(Ticket $ticket, Reply $reply): array
    {
        if ($reply->author_type === null) {
            if (! TicketReads::isCustomerSide($reply)) {
                return ['id' => 0, 'name' => 'Support', 'email' => ''];
            }

            $fromGuest = $ticket->requester_id === null || (string) $ticket->guest_email !== '';

            return ['id' => 0] + ($fromGuest ? self::requester($ticket) : ['name' => '', 'email' => '']);
        }

        $author = $reply->author;
        if ($ticket->requester_type !== null
            && $reply->author_type === $ticket->requester_type
            && (string) $reply->author_id === (string) $ticket->requester_id) {
            return [
                'id' => $author?->getKey() ?? 0,
                'name' => self::displayName($author) ?? $ticket->requester_name,
                'email' => (string) ($author?->email ?? ''),
            ];
        }

        return ['id' => 0, 'name' => self::displayName($author) ?? 'Support', 'email' => ''];
    }

    /**
     * An assigned agent reduced to a display name.
     *
     * @return array{id: int, name: string, email: string}|null
     */
    public static function assignee(Ticket $ticket): ?array
    {
        $assignee = $ticket->assignee;

        return $assignee ? ['id' => 0, 'name' => self::displayName($assignee) ?? 'Support', 'email' => ''] : null;
    }

    public static function attachment(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'original_filename' => $attachment->original_filename,
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
            'url' => $attachment->url,
        ];
    }

    protected static function displayName(mixed $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $name = $user->name ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}

<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Mention;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\MentionNotification;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\StaffDirectory;
use Escalated\Laravel\Support\TicketVisibility;
use Illuminate\Support\Collection;

class MentionService
{
    /**
     * Extract mentioned user IDs from a reply/note body.
     *
     * Supports two formats:
     *
     *   @username   — matched against the user display column
     *
     *   @{Full Name} — matched against the user display column
     *
     * @return array<int> Array of user IDs
     */
    public function extractMentions(string $body): array
    {
        // Match @{Full Name} (braces format). Nothing after the last closing
        // brace can match, so it is not searched.
        preg_match_all('/@\{([^}]+)\}/', substr($body, 0, (int) strrpos($body, '}') + 1), $bracedMatches);

        // Match @username (single word, no braces). An @ that follows a word
        // character is part of an email address (jo@example.com), not a
        // mention, and a trailing full stop ends the sentence, not the name.
        // Text that runs up to a closing brace is inside the braces: skip it.
        $simple = [];
        $parts = preg_split('/([{}])/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($i = 0; $i < count($parts); $i += 2) {
            if (($parts[$i + 1] ?? null) !== '}') {
                preg_match_all('/(?<![A-Za-z0-9_.+-])@([a-zA-Z0-9_.-]+)/', $parts[$i], $simpleMatches);
                array_push($simple, ...array_map(fn ($name) => rtrim($name, '.-'), $simpleMatches[1]));
            }
        }

        $names = array_filter(array_merge($bracedMatches[1] ?? [], $simple), fn ($name) => trim($name) !== '');

        if (empty($names)) {
            return [];
        }

        // The display column falls back to email on hosts without it
        // (no `name` column), as the requester search does.
        $displayColumn = Escalated::userSearchableDisplayColumn();
        $keyName = Escalated::newUserModel()->getKeyName();

        $names = array_values(array_unique(array_map('trim', $names)));

        $users = Escalated::userQuery()
            ->where(function ($query) use ($names, $displayColumn) {
                $query->whereIn($displayColumn, $names);
                if ($displayColumn !== 'email') {
                    // Also try matching email for simple @username format
                    $query->orWhereIn('email', $names);
                }
            })
            ->pluck($keyName)
            ->all();

        return array_values(array_unique($users));
    }

    /**
     * Create mention records and send notifications for the given reply.
     *
     * Only staff-authored content (agent or admin replies and internal
     * notes) mentions anyone. A customer or guest naming an agent in their
     * reply never creates a mention or a notification, so customers cannot
     * ping staff directly.
     *
     * Only agents and admins who can see the ticket are notified. The
     * mention email names the ticket, its subject and a link, so a requester
     * or any other user whose name matches a handle gets no mention row, no
     * email and no in-app notification.
     */
    public function processMentions(Reply $reply, array $mentionedUserIds): void
    {
        if (empty($mentionedUserIds) || ! $this->authoredByStaff($reply)) {
            return;
        }

        $userModel = Escalated::userModel();
        $ticket = $reply->ticket;

        foreach ($mentionedUserIds as $userId) {
            // Don't let the author mention themselves
            if (
                $reply->author_type !== null
                && $reply->author_id == $userId
                && $reply->author_type === (new $userModel)->getMorphClass()
            ) {
                continue;
            }

            $user = Escalated::findUser($userId);

            if (! $user || ! $ticket || ! $this->staffCanSee($user, $ticket)) {
                continue;
            }

            Mention::create([
                'reply_id' => $reply->id,
                'user_id' => $userId,
            ]);

            $user->notify(new MentionNotification($reply));
        }
    }

    /**
     * Whether a mentioned user may be told about this ticket: an agent or
     * admin under the staff gates, within the configured visibility
     * (department or account scoping). TicketVisibility::agentCanAccess()
     * alone is not enough: under the default visibility (`all`) it is true
     * for every user, staff or not.
     */
    private function staffCanSee(mixed $user, Ticket $ticket): bool
    {
        return StaffAccess::isStaff($user) && TicketVisibility::allows($user, $ticket);
    }

    /**
     * Whether the reply's author is an agent or admin. Guest replies have no
     * author; contacts and other non-user authors are never staff.
     */
    public function authoredByStaff(Reply $reply): bool
    {
        if ($reply->author_type === null || $reply->author_id === null) {
            return false;
        }

        return StaffAccess::isStaff($reply->author);
    }

    /**
     * Search agents by name or email for autocomplete. Only users the staff
     * gates (or `escalated.authorization.agent_scope`) treat as agents or
     * admins are suggested.
     */
    public function getAgentSuggestions(string $query): Collection
    {
        $search = Escalated::userQuery()
            ->where(fn ($q) => Escalated::applyUserSearch($q, $query));

        return StaffDirectory::staff($search, 50)
            ->take(10)
            ->map(fn ($user) => StaffDirectory::row($user))
            ->values();
    }
}

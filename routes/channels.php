<?php

use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Http\Middleware\RequireTwoFactor;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\TicketVisibility;
use Escalated\Laravel\Tenancy\TenantBroadcast;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

$isAgent = static fn ($user): bool => StaffAccess::isStaff($user);
$isUser = static fn ($user, $id): bool => $id !== null && $id !== '' && (string) $user->getAuthIdentifier() === (string) $id;
// The host's broadcast auth route does not run RequireTwoFactor.
$twoFactorPending = static fn ($user): bool => RequireTwoFactor::pending(request(), $user) !== null && StaffAccess::isStaff($user);
// As on the routes that show the same data, roles may leave staff without ticket.view.
$mayViewTickets = static fn ($user): bool => StaffAccess::isStaff($user) && CheckPermission::allows($user->getAuthIdentifier(), 'ticket.view');
$isPresence = static fn (): bool => str_starts_with((string) request('channel_name', ''), 'presence-');

// Register both forms so route caches do not embed the tenancy feature flag.
// Legacy channels fail closed whenever tenant isolation is enabled.
foreach (['escalated' => false, 'escalated.tenants.{namespace}' => true] as $prefix => $namespaced) {
    $register = static function (string $suffix, Closure $callback) use ($prefix, $namespaced, $twoFactorPending) {
        Broadcast::channel($prefix.'.'.$suffix, static function ($user, ...$parameters) use ($callback, $namespaced, $twoFactorPending) {
            $namespace = $namespaced ? array_shift($parameters) : null;

            return TenantBroadcast::authorize($user, $namespace, fn () => $twoFactorPending($user) ? false : $callback($user, ...$parameters));
        });
    };
    $register('tickets', fn ($user) => ! $isPresence() && $mayViewTickets($user) && ! TicketVisibility::restricted($user));
    $register('tickets.{ticketId}', static function ($user, $ticketId) use ($isPresence, $isAgent, $mayViewTickets) {
        if (! ctype_digit((string) $ticketId) || ! ($ticket = Ticket::find($ticketId))) {
            return false;
        }
        if (! Gate::forUser($user)->allows('view', $ticket)) {
            return false;
        }
        if ($isAgent($user) && ! $mayViewTickets($user)
            && ! ((string) $ticket->requester_id === (string) $user->getAuthIdentifier() && $ticket->requester_type === $user->getMorphClass())) {
            return false;
        }
        // Laravel strips the presence-/private- prefix before pattern matching.
        // Requesters may receive public updates, but must not join agent presence.
        if ($isPresence()) {
            return $mayViewTickets($user) ? ['id' => $user->getAuthIdentifier(), 'name' => $user->name] : false;
        }

        return true;
    });
    $register('agents.{agentId}', fn ($user, $agentId) => ! $isPresence() && $isUser($user, $agentId));
    // Exact match must precede the session wildcard ("queue" is not a session ID).
    $register('chat.queue', fn ($user) => ! $isPresence() && $mayViewTickets($user) && ! TicketVisibility::restricted($user));
    $register('chat.{sessionId}', static function ($user, $sessionId) use ($isPresence, $isAgent, $isUser, $mayViewTickets) {
        if ($isPresence() || ! ctype_digit((string) $sessionId) || ! ($session = ChatSession::find($sessionId))) {
            return false;
        }

        if (TicketVisibility::restricted($user) && (! $session->ticket || ! TicketVisibility::allows($user, $session->ticket))) {
            return false;
        }

        if ($isAgent($user) && $session->ticket && ! Gate::forUser($user)->allows('view', $session->ticket)) {
            return false;
        }

        return $isAgent($user) ? $mayViewTickets($user) : $isUser($user, $session->agent_id);
    });
}

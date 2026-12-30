<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\ChatSession;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Additional staff restrictions within the current tenant. */
final class TicketVisibility
{
    /** @var array{0: string, 1: list<string>}|null a user and their departments, while a list is checked */
    private static ?array $departmentsOf = null;

    /** @var array{0: string, 1: Model|null}|null a user and their account, while a list is checked */
    private static ?array $accountOf = null;

    /** @var array{0: string, 1: array<string, true>}|null a department and its agents, while a list is checked */
    private static ?array $agentsOf = null;

    /**
     * Run a check of one ticket for many users with its department's agents read once.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function forTicket(Ticket $ticket, \Closure $callback): mixed
    {
        if (config('escalated.visibility', 'all') !== 'department' || $ticket->department_id === null) {
            return $callback();
        }
        $previous = self::$agentsOf;
        self::$agentsOf = [(string) $ticket->department_id, (new Department)->agents()->newPivotStatement()
            ->where('department_id', $ticket->department_id)->pluck('agent_id')->mapWithKeys(fn ($id) => [(string) $id => true])->all()];

        try {
            return $callback();
        } finally {
            self::$agentsOf = $previous;
        }
    }

    /**
     * Run a check of many tickets for one user with their departments and account read once.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function forMany(mixed $user, \Closure $callback): mixed
    {
        if (! self::restricted($user)) {
            return $callback();
        }
        $previous = [self::$departmentsOf, self::$accountOf];
        $key = (string) $user->getKey();

        try {
            if (config('escalated.visibility', 'all') === 'department') {
                self::$departmentsOf = [$key, self::departments($user)->pluck('department_id')->map(fn ($id) => (string) $id)->all()];
            }
            if (config('escalated.accounts.scope_agents', false)) {
                self::$accountOf = [$key, TicketAccounts::resolve($user)];
            }

            return $callback();
        } finally {
            [self::$departmentsOf, self::$accountOf] = $previous;
        }
    }

    public static function actor(): mixed
    {
        return request()->user() ?? auth()->user();
    }

    public static function restricted(mixed $user): bool
    {
        if (! in_array(config('escalated.visibility', 'all'), ['all', 'department'], true)) {
            throw new \LogicException('Escalated visibility must be all or department.');
        }

        return (config('escalated.visibility', 'all') === 'department' || config('escalated.accounts.scope_agents', false))
            && StaffAccess::isStaff($user) && ! StaffAccess::isAdmin($user);
    }

    public static function apply(Builder $query, mixed $user): void
    {
        if (! self::restricted($user)) {
            return;
        }

        if (config('escalated.visibility', 'all') === 'department') {
            $query->whereIn($query->qualifyColumn('department_id'), self::departments($user));
        }
        if (config('escalated.accounts.scope_agents', false)) {
            $account = TicketAccounts::resolve($user);
            if (! $account) {
                $query->whereRaw('1 = 0');
            } else {
                TicketAccounts::constrain($query, ['type' => $account->getMorphClass(), 'id' => (string) $account->getKey()]);
            }
        }
    }

    public static function allows(mixed $user, Ticket $ticket): bool
    {
        if (! self::restricted($user)) {
            return true;
        }
        if (config('escalated.visibility', 'all') === 'department'
            && ($ticket->department_id === null || ! self::isMember($user, $ticket->department_id))) {
            return false;
        }
        if (config('escalated.accounts.scope_agents', false)) {
            $account = self::$accountOf !== null && self::$accountOf[0] === (string) $user->getKey()
                ? self::$accountOf[1]
                : TicketAccounts::resolve($user);

            return $account && $ticket->account_type === $account->getMorphClass()
                && (string) $ticket->account_id === (string) $account->getKey();
        }

        return true;
    }

    private static function isMember(mixed $user, int|string $departmentId): bool
    {
        if (self::$departmentsOf !== null && self::$departmentsOf[0] === (string) $user->getKey()) {
            return in_array((string) $departmentId, self::$departmentsOf[1], true);
        }
        if (self::$agentsOf !== null && self::$agentsOf[0] === (string) $departmentId) {
            return isset(self::$agentsOf[1][(string) $user->getKey()]);
        }

        return self::departments($user)->where('department_id', $departmentId)->exists();
    }

    private static function departments(mixed $user): QueryBuilder
    {
        // Query the package pivot directly: host identities may use another connection.
        return (new Department)->agents()->newPivotStatement()
            ->where('agent_id', $user->getKey())->select('department_id');
    }

    /** Check an assignment candidate or a per-agent broadcast recipient. */
    public static function agentCanAccess(Model|int|string $agent, Ticket|ChatSession $record): bool
    {
        if (config('escalated.visibility', 'all') === 'all' && ! config('escalated.accounts.scope_agents', false)) {
            return true;
        }
        $agent = $agent instanceof Model ? $agent : Escalated::findUser($agent);
        $ticket = $record instanceof Ticket ? $record : $record->ticket;

        return $ticket !== null && StaffAccess::isStaff($agent) && self::allows($agent, $ticket);
    }

    /** Raw report queries must explicitly inherit the Ticket visibility boundary. */
    public static function query(string $table, string $ticketColumn = 'ticket_id'): QueryBuilder
    {
        $query = Escalated::query($table);
        if (self::restricted(self::actor())) {
            $query->whereIn($table.'.'.$ticketColumn, Ticket::query()->select((new Ticket)->qualifyColumn('id')));
        }

        return $query;
    }
}

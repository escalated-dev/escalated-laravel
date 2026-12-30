<?php

namespace Escalated\Laravel\Http\Middleware;

use Closure;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Support\AccessFeatures;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(403, 'Unauthorized.');
        }

        if (self::allows($user->getKey(), $permission)) {
            return $next($request);
        }

        abort(403, 'You do not have the required permission: '.$permission);
    }

    /**
     * Whether the user may do what the permission covers. While roles &
     * permissions is switched off the host gates decide everything, so this
     * is always true; callers have already checked the gate.
     */
    public static function allows(int|string $userId, string $permissionSlug): bool
    {
        return ! AccessFeatures::rolesPermissions() || self::userHasPermission($userId, $permissionSlug);
    }

    /**
     * Those of the users who may do what the permission covers, a query per 500 users.
     *
     * @template TUsers of Collection
     *
     * @param  TUsers  $users
     * @return TUsers
     */
    public static function holders(Collection $users, string $permissionSlug): Collection
    {
        if (! AccessFeatures::rolesPermissions() || $users->isEmpty()) {
            return $users;
        }

        $userColumn = Escalated::table('role_user').'.user_id';
        $holders = $users->map(fn ($user) => $user->getKey())->chunk(500)
            ->flatMap(fn ($ids) => self::permissionsOfUsers()
                ->where(Escalated::table('permissions').'.slug', $permissionSlug)
                ->whereIn($userColumn, $ids->values()->all())
                ->distinct()->pluck($userColumn))
            ->mapWithKeys(fn ($id) => [(string) $id => true]);

        return $users->filter(fn ($user) => $holders->has((string) $user->getKey()));
    }

    public static function userHasPermission(int|string $userId, string $permissionSlug): bool
    {
        return Escalated::query(Escalated::table('role_user'))
            ->join(Escalated::table('role_permission'), Escalated::table('role_user').'.role_id', '=', Escalated::table('role_permission').'.role_id')
            ->join(Escalated::table('permissions'), Escalated::table('role_permission').'.permission_id', '=', Escalated::table('permissions').'.id')
            ->where(Escalated::table('role_user').'.user_id', $userId)
            ->where(Escalated::table('permissions').'.slug', $permissionSlug)
            ->exists();
    }

    /**
     * All permission slugs granted to the user (via their roles).
     * Returns [] if the permission tables are not present yet, so use it only
     * where fewer permissions allow less.
     *
     * @return list<string>
     */
    public static function userPermissions(int|string $userId): array
    {
        try {
            return self::permissionSlugs(self::permissionQuery($userId));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The same from the write connection, and a failed lookup throws. For checks that limit what a user
     * may hold, where [] would allow more.
     *
     * @return list<string>
     */
    public static function userPermissionsOrFail(int|string $userId): array
    {
        return self::permissionSlugs(self::permissionQuery($userId)->useWritePdo());
    }

    private static function permissionQuery(int|string $userId): Builder
    {
        return self::permissionsOfUsers()->where(Escalated::table('role_user').'.user_id', $userId);
    }

    private static function permissionsOfUsers(): Builder
    {
        return Escalated::query(Escalated::table('role_user'))
            ->join(Escalated::table('role_permission'), Escalated::table('role_user').'.role_id', '=', Escalated::table('role_permission').'.role_id')
            ->join(Escalated::table('permissions'), Escalated::table('role_permission').'.permission_id', '=', Escalated::table('permissions').'.id');
    }

    /** @return list<string> */
    private static function permissionSlugs(Builder $query): array
    {
        return $query->pluck(Escalated::table('permissions').'.slug')->unique()->values()->all();
    }
}

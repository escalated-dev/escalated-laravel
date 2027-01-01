<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Support\AccessFeatures;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Maps an SSO identity to a host user: match by email (case-insensitive,
 * refused when it matches more than one),
 * create one only when escalated.sso.create_users is on, and replace the
 * user's Escalated roles with the asserted role when roles & permissions and
 * escalated.sso.sync_roles are both on. SSO never touches the host's admin
 * or agent gates.
 */
class SsoUserResolver
{
    public function __construct(protected TenantContext $tenants) {}

    /**
     * @param  array{email: string, name: string, role: string}  $identity
     *
     * @throws SsoException
     */
    public function resolve(array $identity): Model
    {
        $email = $identity['email'];

        // From the write connection, so an account or email changed a moment
        // ago is seen.
        $matches = Escalated::userQuery()->useWritePdo()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->limit(2)->get();
        if ($matches->count() > 1) {
            throw new SsoException("SSO refused: more than one user has the email [{$email}] in different letter case.");
        }

        /** @var Model|null $user */
        $user = $matches->first();

        if (! $user) {
            if (! config('escalated.sso.create_users', false)) {
                throw new SsoException("SSO refused: no user has the email [{$email}] and escalated.sso.create_users is off.");
            }

            $user = $this->create($identity);
        } elseif (! $this->tenants->canAccess($user)) {
            throw new SsoException("SSO refused: [{$email}] has no access to this tenant.");
        }

        $this->syncRole($user, $identity['role']);

        return $user;
    }

    /**
     * In tenant mode the account stays only if the host gave it access to the
     * tenant while it was saved; Escalated cannot establish membership.
     *
     * @throws SsoException
     */
    protected function create(array $identity): Model
    {
        $email = $identity['email'];
        $user = Escalated::newUserModel();
        $user->forceFill([
            'name' => $identity['name'] !== '' ? $identity['name'] : Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make(Str::random(64)),
        ]);

        if (! $this->tenants->enabled()) {
            $user->save();

            return $user;
        }

        try {
            $user->getConnection()->transaction(function () use ($user, $email) {
                $user->save();
                if (! $this->tenants->canAccess($user)) {
                    throw new SsoException("SSO refused: the host gave the new user [{$email}] no access to this tenant.");
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new SsoException("SSO refused: [{$email}] has an account without access to this tenant.", 0, $e);
        }

        return $user;
    }

    protected function syncRole(Model $user, string $roleSlug): void
    {
        if ($roleSlug === '' || ! AccessFeatures::rolesPermissions() || ! config('escalated.sso.sync_roles', false)) {
            return;
        }

        $role = Role::where('slug', $roleSlug)->first();
        if (! $role) {
            return;
        }

        Escalated::query(Escalated::table('role_user'))->where('user_id', $user->getKey())->delete();
        Escalated::query(Escalated::table('role_user'))->insert(['user_id' => $user->getKey(), 'role_id' => $role->id]);
    }
}

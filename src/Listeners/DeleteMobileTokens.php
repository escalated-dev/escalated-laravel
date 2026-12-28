<?php

namespace Escalated\Laravel\Listeners;

use Escalated\Laravel\Escalated;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;

/**
 * Signs a user out of the mobile API when their password is reset. Mobile
 * sign-in tokens are the ones whose only ability is `customer`; extension,
 * MCP and staff tokens stay until they are revoked.
 */
class DeleteMobileTokens
{
    public function handle(PasswordReset $event): void
    {
        $user = $event->user;
        if (! $user instanceof Model) {
            return;
        }

        $this->deleteTokens($user);

        // Until the reset is committed, a sign-in with the old password can
        // still add one.
        if ($user->getConnection()->transactionLevel() > 0) {
            $user->getConnection()->afterCommit(fn () => $this->deleteTokens($user));
        }
    }

    private function deleteTokens(Model $user): void
    {
        // The new password is already saved, so a failure here is reported
        // and does not fail the reset.
        rescue(function () use ($user) {
            // db(), not the model: a reset on the host's own page has no
            // current tenant, and it covers the user's tokens in every one.
            $table = fn () => Escalated::db()->table(Escalated::table('api_tokens'));

            // From the write connection: a read replica may miss new tokens.
            $ids = $table()->useWritePdo()
                ->where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', $user->getKey())
                ->get(['id', 'abilities'])
                ->filter(fn ($token) => json_decode((string) $token->abilities, true) === ['customer'])
                ->pluck('id');

            $table()->whereIn('id', $ids)->delete();
        });
    }
}

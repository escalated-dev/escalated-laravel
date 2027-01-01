<?php

namespace Escalated\Laravel\Services;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * Single-use message IDs for SSO: the AuthnRequest IDs Escalated issued
 * (`saml_request`), and the SAML assertion IDs (`saml_assertion`) and JWT
 * `jti`s (`jwt`) it has accepted. Rows expire at `expires_at` (Unix seconds)
 * and are pruned on write.
 *
 * The table belongs to the installation, not to a tenant, so in tenant mode the
 * ID is kept together with its tenant: each has an identity provider of its own,
 * and two of them may use the same ID.
 */
class SsoMessageIds
{
    public function __construct(protected TenantContext $tenants) {}

    /** Store an ID that a later message must name (an issued request). */
    public function remember(string $kind, string $id, int $expiresAt): void
    {
        $this->prune();

        $this->table()->insert(['kind' => $kind, 'message_id' => $this->key($id), 'expires_at' => $expiresAt]);
    }

    /** Remove an unexpired remembered ID: true only the first time. */
    public function consume(string $kind, string $id): bool
    {
        return $this->table()
            ->where('kind', $kind)
            ->where('message_id', $this->key($id))
            ->where('expires_at', '>', time())
            ->delete() === 1;
    }

    /** Record an ID as used: true the first time, false on a replay. */
    public function claim(string $kind, string $id, int $expiresAt): bool
    {
        $this->prune();

        try {
            // PostgreSQL refuses every later query of a transaction in which one
            // failed, so the insert gets a savepoint if there is one open.
            Escalated::db()->transaction(fn () => $this->table()->insert(['kind' => $kind, 'message_id' => $this->key($id), 'expires_at' => $expiresAt]));
        } catch (QueryException) {
            return false;
        }

        return true;
    }

    protected function prune(): void
    {
        $this->table()->where('expires_at', '<=', time())->delete();
    }

    protected function table(): Builder
    {
        // Not query(), which refuses the installation's tables in tenant mode.
        return Escalated::db()->table(Escalated::table('sso_message_ids'));
    }

    protected function key(string $id): string
    {
        if (! $this->tenants->enabled()) {
            return $id;
        }

        // With the length first, as both parts may contain any separator.
        $tenant = $this->tenants->id();

        return hash('sha256', strlen($tenant).'|'.$tenant.'|'.$id);
    }
}

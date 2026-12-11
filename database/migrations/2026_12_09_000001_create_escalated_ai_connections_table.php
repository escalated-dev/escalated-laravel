<?php

use Escalated\Laravel\Database\Migration;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Schema\Blueprint;

/*
 * AI assist provider connections (docs/ai-assist.md). An admin adds one or
 * more; the API key is encrypted with the application key and never sent to
 * the browser. Additive: nothing reads this table while AI assist is off.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = Escalated::table('ai_connections');
        $index = 'esc_ai_connections_'.substr(sha1($table), 0, 12);

        Escalated::schema()->create($table, function (Blueprint $blueprint) use ($index) {
            $blueprint->id();
            $tenant = $blueprint->string('tenant_id', 128)->default('');
            if (in_array(Escalated::db()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $tenant->charset('utf8mb4')->collation('utf8mb4_bin');
            } elseif (Escalated::db()->getDriverName() === 'pgsql') {
                $tenant->collation('C');
            }
            $blueprint->string('name', 100);
            $blueprint->string('driver', 32);
            $blueprint->string('base_url', 500);
            // Encrypted ciphertext, so longer than any provider key.
            $blueprint->text('api_key')->nullable();
            $blueprint->string('model', 200);
            $blueprint->boolean('is_active')->default(true);
            $blueprint->timestamps();

            $blueprint->index('tenant_id', $index.'_tenant');
        });
    }

    public function down(): void
    {
        Escalated::schema()->dropIfExists(Escalated::table('ai_connections'));
    }
};

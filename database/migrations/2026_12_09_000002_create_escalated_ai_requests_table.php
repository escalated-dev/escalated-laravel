<?php

use Escalated\Laravel\Database\Migration;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Schema\Blueprint;

/*
 * AI assist usage log (docs/ai-assist.md): one row per request an agent makes.
 * Metadata only unless the admin turns on `ai_log_content`, in which case the
 * prompt and response are stored encrypted. No foreign keys: a row outlives
 * the ticket, the connection and the user it names.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = Escalated::table('ai_requests');
        $index = 'esc_ai_requests_'.substr(sha1($table), 0, 12);

        Escalated::schema()->create($table, function (Blueprint $blueprint) use ($index) {
            $blueprint->id();
            $tenant = $blueprint->string('tenant_id', 128)->default('');
            if (in_array(Escalated::db()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $tenant->charset('utf8mb4')->collation('utf8mb4_bin');
            } elseif (Escalated::db()->getDriverName() === 'pgsql') {
                $tenant->collation('C');
            }
            Escalated::userForeignColumn($blueprint, 'user_id')->nullable();
            $blueprint->unsignedBigInteger('ticket_id')->nullable();
            $blueprint->unsignedBigInteger('ai_connection_id')->nullable();
            $blueprint->string('feature', 32);
            $blueprint->string('model', 200)->nullable();
            $blueprint->unsignedInteger('input_tokens')->nullable();
            $blueprint->unsignedInteger('output_tokens')->nullable();
            $blueprint->unsignedInteger('duration_ms')->nullable();
            $blueprint->string('status', 16);
            $blueprint->string('error', 500)->nullable();
            $blueprint->longText('prompt')->nullable();
            $blueprint->longText('response')->nullable();
            $blueprint->timestamps();

            $blueprint->index('tenant_id', $index.'_tenant');
            $blueprint->index('created_at', $index.'_created');
        });
    }

    public function down(): void
    {
        Escalated::schema()->dropIfExists(Escalated::table('ai_requests'));
    }
};

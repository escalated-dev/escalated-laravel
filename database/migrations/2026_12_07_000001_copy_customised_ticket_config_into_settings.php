<?php

use Escalated\Laravel\Database\Migration;
use Illuminate\Support\Facades\DB;

/**
 * These four ticket settings used to be read only from
 * config('escalated.tickets.*'); the rows the settings migration seeded were
 * shown on the Settings page but never applied. Now the stored setting wins,
 * so a host that customised the config and never saved the page would
 * silently switch to the seeded defaults.
 *
 * Where a row still holds the seeded default and the config differs, copy the
 * config value in, so the value in effect stays the same. A row an admin
 * changed is left alone, and a missing row is left to the config fallback.
 * Running it again changes nothing.
 */
return new class extends Migration
{
    /** Setting key => the default the settings migration seeded. */
    protected const SEEDED_DEFAULTS = [
        'allow_customer_close' => '1',
        'auto_close_resolved_after_days' => '7',
        'max_attachments_per_reply' => '5',
        'max_attachment_size_kb' => '10240',
    ];

    public function up(): void
    {
        $table = config('escalated.table_prefix', 'escalated_').'settings';

        foreach (self::SEEDED_DEFAULTS as $key => $seeded) {
            $configured = config('escalated.tickets.'.$key);

            if ($configured === null) {
                continue;
            }

            $value = $key === 'allow_customer_close'
                ? (filter_var($configured, FILTER_VALIDATE_BOOLEAN) ? '1' : '0')
                : (string) (int) $configured;

            if ($value === $seeded) {
                continue;
            }

            DB::connection($this->getConnection())->table($table)
                ->where('key', $key)
                ->where('value', $seeded)
                ->update(['value' => $value, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // The rows hold what was in effect before; there is nothing to undo.
    }
};

<?php

use Escalated\Laravel\Database\Migration;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Schema\Blueprint;

/** Deleting an attachment looks for others that use the same file. */
return new class extends Migration
{
    public function up(): void
    {
        $table = Escalated::table('attachments');

        Escalated::schema()->table($table, fn (Blueprint $blueprint) => $blueprint->index('path', $this->index($table)));
    }

    public function down(): void
    {
        $table = Escalated::table('attachments');

        Escalated::schema()->table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($this->index($table)));
    }

    private function index(string $table): string
    {
        return 'esc_attachments_'.substr(sha1($table), 0, 12).'_path';
    }
};

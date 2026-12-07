<?php

use Escalated\Laravel\Models\EscalatedSettings;

/*
 * The ticket settings used to be read from config only. On upgrade, a host's
 * customised config must stay in effect unless an admin saved the setting.
 */

function runCopyTicketConfigMigration(): void
{
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_07_000001_copy_customised_ticket_config_into_settings.php';
    $migration->up();
    EscalatedSettings::flushCache();
}

function storedSetting(string $key): ?string
{
    return EscalatedSettings::where('key', $key)->value('value');
}

it('copies customised config over the untouched seeded defaults', function () {
    config([
        'escalated.tickets.allow_customer_close' => false,
        'escalated.tickets.auto_close_resolved_after_days' => 30,
        'escalated.tickets.max_attachments_per_reply' => 2,
        'escalated.tickets.max_attachment_size_kb' => 2048,
    ]);
    foreach (['allow_customer_close' => '1', 'auto_close_resolved_after_days' => '7', 'max_attachments_per_reply' => '5', 'max_attachment_size_kb' => '10240'] as $key => $seeded) {
        EscalatedSettings::set($key, $seeded);
    }

    runCopyTicketConfigMigration();

    expect(storedSetting('allow_customer_close'))->toBe('0')
        ->and(storedSetting('auto_close_resolved_after_days'))->toBe('30')
        ->and(storedSetting('max_attachments_per_reply'))->toBe('2')
        ->and(storedSetting('max_attachment_size_kb'))->toBe('2048')
        ->and(EscalatedSettings::allowCustomerClose())->toBeFalse()
        ->and(EscalatedSettings::autoCloseResolvedAfterDays())->toBe(30);
});

it('never overwrites a value an admin saved', function () {
    config([
        'escalated.tickets.auto_close_resolved_after_days' => 30,
        'escalated.tickets.max_attachments_per_reply' => 2,
    ]);
    EscalatedSettings::set('auto_close_resolved_after_days', '3');
    EscalatedSettings::set('max_attachments_per_reply', '10');

    runCopyTicketConfigMigration();

    expect(storedSetting('auto_close_resolved_after_days'))->toBe('3')
        ->and(storedSetting('max_attachments_per_reply'))->toBe('10');
});

it('changes nothing for a host on the default config, and is safe to run twice', function () {
    $before = EscalatedSettings::orderBy('key')->pluck('value', 'key')->all();

    runCopyTicketConfigMigration();
    runCopyTicketConfigMigration();

    expect(EscalatedSettings::orderBy('key')->pluck('value', 'key')->all())->toBe($before);

    config(['escalated.tickets.max_attachments_per_reply' => 2]);
    runCopyTicketConfigMigration();
    runCopyTicketConfigMigration();

    expect(storedSetting('max_attachments_per_reply'))->toBe('2');
});

it('leaves a missing row to the config fallback', function () {
    EscalatedSettings::where('key', 'max_attachment_size_kb')->delete();
    config(['escalated.tickets.max_attachment_size_kb' => 2048]);

    runCopyTicketConfigMigration();

    expect(storedSetting('max_attachment_size_kb'))->toBeNull()
        ->and(EscalatedSettings::maxAttachmentSizeKb())->toBe(2048);
});

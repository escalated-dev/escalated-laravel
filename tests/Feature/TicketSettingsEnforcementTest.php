<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Policies\TicketPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * The admin Settings page saves allow_customer_close,
 * auto_close_resolved_after_days, max_attachments_per_reply and
 * max_attachment_size_kb. The saved value wins; the config value is only the
 * fallback for an install that never saved one.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Route::get('/login', fn () => 'login')->name('login');
    Storage::fake('local');
});

function settingsRequesterTicket($user, array $attributes = []): Ticket
{
    return Ticket::factory()->create(array_merge([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->getKey(),
        'status' => TicketStatus::Open,
    ], $attributes));
}

it('refuses a portal close when the saved setting turns customer close off', function () {
    config(['escalated.tickets.allow_customer_close' => true]);
    EscalatedSettings::set('allow_customer_close', '0');

    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.close', $ticket->reference))
        ->assertForbidden();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Open);
});

it('allows a portal close when the saved setting turns customer close on', function () {
    config(['escalated.tickets.allow_customer_close' => false]);
    EscalatedSettings::set('allow_customer_close', '1');

    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.close', $ticket->reference))
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('applies the saved customer close setting in the ticket policy', function () {
    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);
    $policy = app(TicketPolicy::class);

    config(['escalated.tickets.allow_customer_close' => true]);
    EscalatedSettings::set('allow_customer_close', '0');
    expect($policy->close($user, $ticket))->toBeFalse();

    config(['escalated.tickets.allow_customer_close' => false]);
    EscalatedSettings::set('allow_customer_close', '1');
    expect($policy->close($user, $ticket))->toBeTrue();
});

it('refuses a mobile close when the saved setting turns customer close off', function () {
    config(['escalated.tickets.allow_customer_close' => true]);
    EscalatedSettings::set('allow_customer_close', '0');

    $user = $this->createTestUser();
    $token = ApiToken::createToken($user, 'Mobile Token', ['customer'])['plainTextToken'];
    $ticket = settingsRequesterTicket($user);

    $this->postJson("/support/api/v1/mobile/tickets/{$ticket->reference}/close", [], ['Authorization' => 'Bearer '.$token])
        ->assertForbidden();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Open);
});

it('auto-closes resolved tickets after the saved number of days', function () {
    config(['escalated.tickets.auto_close_resolved_after_days' => 30]);
    EscalatedSettings::set('auto_close_resolved_after_days', '2');

    $ticket = Ticket::factory()->create([
        'status' => TicketStatus::Resolved,
        'resolved_at' => now()->subDays(3),
    ]);

    $this->artisan('escalated:close-resolved')->assertSuccessful();

    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('caps portal reply attachments at the saved per-reply limit', function () {
    config(['escalated.tickets.max_attachments_per_reply' => 5]);
    EscalatedSettings::set('max_attachments_per_reply', '2');

    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), [
            'body' => 'Three files',
            'attachments' => [
                UploadedFile::fake()->create('a.pdf', 10),
                UploadedFile::fake()->create('b.pdf', 10),
                UploadedFile::fake()->create('c.pdf', 10),
            ],
        ])
        ->assertSessionHasErrors('attachments');

    expect(Reply::where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('caps attachments on a new portal ticket at the saved per-reply limit', function () {
    EscalatedSettings::set('max_attachments_per_reply', '1');

    $user = $this->createTestUser();

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.store'), [
            'subject' => 'Two files',
            'description' => 'Two files attached.',
            'attachments' => [
                UploadedFile::fake()->create('a.pdf', 10),
                UploadedFile::fake()->create('b.pdf', 10),
            ],
        ])
        ->assertSessionHasErrors('attachments');
});

it('rejects a portal reply attachment over the saved size limit', function () {
    config(['escalated.tickets.max_attachment_size_kb' => 10240]);
    EscalatedSettings::set('max_attachment_size_kb', '512');

    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), [
            'body' => 'Big file',
            'attachments' => [UploadedFile::fake()->create('big.pdf', 600)],
        ])
        ->assertSessionHasErrors('attachments.0');
});

it('applies the saved attachment limits to guest replies', function () {
    EscalatedSettings::set('max_attachments_per_reply', '1');
    EscalatedSettings::set('max_attachment_size_kb', '512');

    $ticket = Ticket::factory()->create(['requester_type' => null, 'requester_id' => null]);
    $token = $this->guestToken($ticket);

    $this->post(route('escalated.guest.tickets.reply', $token), [
        'body' => 'Two files',
        'attachments' => [
            UploadedFile::fake()->create('a.pdf', 10),
            UploadedFile::fake()->create('b.pdf', 10),
        ],
    ])->assertSessionHasErrors('attachments');

    $this->post(route('escalated.guest.tickets.reply', $token), [
        'body' => 'Big file',
        'attachments' => [UploadedFile::fake()->create('big.pdf', 600)],
    ])->assertSessionHasErrors('attachments.0');

    expect(Reply::where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('applies the saved attachment limits to mobile guest replies', function () {
    EscalatedSettings::set('max_attachments_per_reply', '1');

    $ticket = Ticket::factory()->create(['requester_type' => null, 'requester_id' => null]);
    $token = $this->guestToken($ticket);

    $this->postJson("/support/api/v1/mobile/guest/tickets/{$token}/replies", [
        'email' => 'guest@example.com',
        'body' => 'Two files',
        'attachments' => [
            UploadedFile::fake()->create('a.pdf', 10),
            UploadedFile::fake()->create('b.pdf', 10),
        ],
    ])->assertJsonValidationErrors('attachments');
});

it('falls back to the config values when nothing is saved', function () {
    // The settings migration seeds a row per key; an install without one
    // (deleted, or a table created another way) uses the config value.
    EscalatedSettings::where('key', 'max_attachments_per_reply')->delete();
    config(['escalated.tickets.max_attachments_per_reply' => 1]);

    $user = $this->createTestUser();
    $ticket = settingsRequesterTicket($user);

    $this->actingAs($user)
        ->post(route('escalated.customer.tickets.reply', $ticket->reference), [
            'body' => 'Two files',
            'attachments' => [
                UploadedFile::fake()->create('a.pdf', 10),
                UploadedFile::fake()->create('b.pdf', 10),
            ],
        ])
        ->assertSessionHasErrors('attachments');
});

<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Policies\TicketPolicy;

it('falls back to tickets.allow_customer_close when no customer close setting is saved', function () {
    EscalatedSettings::where('key', 'allow_customer_close')->delete();

    $user = $this->createTestUser();
    $ticket = Ticket::factory()->create([
        'requester_type' => $user->getMorphClass(),
        'requester_id' => $user->getKey(),
    ]);
    $policy = app(TicketPolicy::class);

    config()->set('escalated.tickets.allow_customer_close', true);
    expect($policy->close($user, $ticket))->toBeTrue();

    config()->set('escalated.tickets.allow_customer_close', false);
    expect($policy->close($user, $ticket))->toBeFalse();
});

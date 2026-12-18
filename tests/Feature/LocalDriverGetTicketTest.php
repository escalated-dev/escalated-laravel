<?php

use Escalated\Laravel\Drivers\LocalDriver;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/*
 * getTicket() takes an id or a reference. A reference is whatever
 * Ticket::generateReference() made from the ticket_reference_prefix setting
 * at the time, not always ESC-.
 */

it('finds a ticket by a reference with any prefix', function (string $prefix) {
    EscalatedSettings::set('ticket_reference_prefix', $prefix);
    $ticket = Ticket::factory()->create(['reference' => null])->fresh();

    expect($ticket->reference)->toStartWith($prefix.'-');
    expect(app(LocalDriver::class)->getTicket($ticket->reference)->is($ticket))->toBeTrue();
})->with(['ESC', 'Help', 'HD2', '2024']);

it('still finds a ticket by its id, as an int or a numeric string', function () {
    $ticket = Ticket::factory()->create();
    $driver = app(LocalDriver::class);

    expect($driver->getTicket($ticket->id)->is($ticket))->toBeTrue()
        ->and($driver->getTicket((string) $ticket->id)->is($ticket))->toBeTrue();
});

it('fails for an unknown reference', function () {
    app(LocalDriver::class)->getTicket('Help-99999');
})->throws(ModelNotFoundException::class);

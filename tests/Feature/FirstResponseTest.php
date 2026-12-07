<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => (bool) $user->is_agent);
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Notification::fake();
    $this->customer = $this->createTestUser(['email' => 'customer@example.com']);
    $this->ticket = Ticket::factory()->create([
        'requester_type' => $this->customer->getMorphClass(), 'requester_id' => $this->customer->id,
    ]);
});

function authorlessReply(Ticket $ticket, array $attributes = []): Reply
{
    return Reply::create($attributes + [
        'ticket_id' => $ticket->id, 'body' => 'Hello', 'is_internal_note' => false,
        'type' => 'reply', 'author_type' => null, 'author_id' => null,
    ]);
}

it('records an agent reply as the first response', function () {
    $this->ticket->addReply($this->createAgent(), 'Looking into it.');

    expect($this->ticket->fresh()->first_response_at)->not->toBeNull();
});

it('does not count an automatic workflow reply as the first response', function () {
    authorlessReply($this->ticket, ['body' => 'We got your request.', 'metadata' => ['workflow_id' => 1]]);

    expect($this->ticket->fresh()->first_response_at)->toBeNull();
});

it('does not count a guest\'s own reply as the first response in guest_user mode', function () {
    EscalatedSettings::set('guest_policy_mode', 'guest_user');
    EscalatedSettings::set('guest_policy_user_id', (string) $this->customer->id);
    $this->ticket->update(['guest_name' => 'Gina', 'guest_email' => 'gina@example.com']);

    authorlessReply($this->ticket, ['body' => 'Any news?']);

    expect($this->ticket->fresh()->first_response_at)->toBeNull();
});

it('does not count the requester\'s reply or an internal note as the first response', function () {
    $this->ticket->addReply($this->customer, 'Any news?');
    $this->ticket->addReply($this->createAgent(), 'Customer is waiting.', isNote: true);

    expect($this->ticket->fresh()->first_response_at)->toBeNull();
});

it('does not count a reply from another customer as the first response', function () {
    $this->ticket->addReply($this->createTestUser(['email' => 'colleague@example.com']), 'Same problem here.');

    expect($this->ticket->fresh()->first_response_at)->toBeNull();
});

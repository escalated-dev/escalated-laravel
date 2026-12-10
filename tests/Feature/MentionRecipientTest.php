<?php

use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Mention;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\MentionNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/*
 * Who an @-mention notifies. The mention email names the ticket, its
 * subject and a link, so only agents and admins who can see the ticket may
 * get one. A requester or any other user whose name matches a handle gets
 * no mention row, no email and no in-app notification.
 */

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    Notification::fake();

    $this->author = $this->createAgent(['name' => 'Sam', 'email' => 'sam@example.com']);
    $this->requester = $this->createTestUser(['name' => 'Carol', 'email' => 'carol@example.com']);
    $this->ticket = Ticket::factory()->create([
        'requester_type' => $this->requester->getMorphClass(),
        'requester_id' => $this->requester->id,
        'subject' => 'Refund dispute',
    ]);

    // Start counting after the new-ticket email to the requester.
    Notification::fake();
});

function postMentionNote(object $test, string $body): void
{
    $test->actingAs($test->author)
        ->post(route('escalated.agent.tickets.note', $test->ticket->reference), ['body' => $body])
        ->assertRedirect();
}

function postMentionReply(object $test, string $body): void
{
    $test->actingAs($test->author)
        ->post(route('escalated.agent.tickets.reply', $test->ticket->reference), ['body' => $body])
        ->assertRedirect();
}

it('does not notify the requester named in an internal note', function () {
    postMentionNote($this, '@Carol is about to churn, offer the refund.');

    expect(Mention::count())->toBe(0);
    Notification::assertNothingSentTo($this->requester);
});

it('does not notify a non-staff user named in an internal note', function () {
    $stranger = $this->createTestUser(['name' => 'Dave', 'email' => 'dave@example.com']);

    postMentionNote($this, 'cc @Dave and @{Dave} on the internal plan.');

    expect(Mention::count())->toBe(0);
    Notification::assertNothingSentTo($stranger);
});

it('notifies a staff member named in an internal note exactly once', function () {
    $dana = $this->createAgent(['name' => 'Dana', 'email' => 'dana@example.com']);
    $stranger = $this->createTestUser(['name' => 'Dave', 'email' => 'dave@example.com']);

    postMentionNote($this, '@Dana can you check this? @Carol @Dave');

    expect(Mention::pluck('user_id')->all())->toBe([$dana->id]);
    Notification::assertSentToTimes($dana, MentionNotification::class, 1);
    Notification::assertNothingSentTo($this->requester);
    Notification::assertNothingSentTo($stranger);
});

it('notifies an admin named in an internal note', function () {
    $admin = $this->createAdmin(['name' => 'Ada', 'email' => 'ada@example.com']);

    postMentionNote($this, 'Over to you @Ada.');

    Notification::assertSentToTimes($admin, MentionNotification::class, 1);
});

it('does not notify an agent who cannot see the ticket', function () {
    config(['escalated.visibility' => 'department']);
    $support = Department::factory()->create();
    $billing = Department::factory()->create();
    $support->agents()->attach($this->author->id);
    $this->ticket->update(['department_id' => $support->id]);
    $outsider = $this->createAgent(['name' => 'Otto', 'email' => 'otto@example.com']);
    $billing->agents()->attach($outsider->id);

    postMentionNote($this, '@Otto any idea?');

    expect(Mention::count())->toBe(0);
    Notification::assertNothingSentTo($outsider);
});

it('does not notify a non-staff user named in a public reply', function () {
    $stranger = $this->createTestUser(['name' => 'Dave', 'email' => 'dave@example.com']);

    postMentionReply($this, 'Thanks, @Dave from accounts will follow up.');

    expect(Mention::count())->toBe(0);
    Notification::assertNothingSentTo($stranger);
});

it('sends the requester named in a public reply the usual reply email, not a mention', function () {
    postMentionReply($this, 'Thanks @Carol, we are on it.');

    expect(Mention::count())->toBe(0);
    Notification::assertNotSentTo($this->requester, MentionNotification::class);
    Notification::assertSentToTimes($this->requester, TicketReplyNotification::class, 1);
});

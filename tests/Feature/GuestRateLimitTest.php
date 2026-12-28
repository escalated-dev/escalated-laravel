<?php

use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Ticket;

beforeEach(function () {
    EscalatedSettings::set('guest_tickets_enabled', '1');
    EscalatedSettings::set('widget_enabled', '1');
    EscalatedSettings::set('chat_enabled', '1');
});

it('limits anonymous submissions before creating a ticket and keeps reads on a separate quota', function (string $path) {
    config(['escalated.guest_rate_limits.submissions_per_minute' => 2]);
    $this->postJson($path, [])->assertUnprocessable();
    $this->postJson($path, [])->assertUnprocessable();
    $this->postJson($path, [
        'name' => 'Guest', 'email' => 'guest@example.com',
        'guest_name' => 'Guest', 'guest_email' => 'guest@example.com',
        'subject' => 'Help', 'description' => 'Details',
    ])->assertTooManyRequests()->assertHeader('Retry-After');
    expect(Ticket::count())->toBe(0);
    $this->getJson('/support/widget/config')->assertOk();
})->with([
    'browser' => '/support/guest',
    'mobile' => '/support/api/v1/mobile/guest/tickets',
    'widget' => '/support/widget/tickets',
    'chat' => '/support/widget/chat/start',
]);

it('shares the submission quota across public transports and ignores claimed email or token changes', function () {
    config(['escalated.guest_rate_limits.submissions_per_minute' => 2]);
    $this->postJson('/support/guest', ['guest_email' => 'one@example.com'])->assertUnprocessable();
    $this->postJson('/support/api/v1/mobile/guest/tickets', ['email' => 'two@example.com'])->assertUnprocessable();
    $this->postJson('/support/widget/tickets', ['email' => 'three@example.com'])->assertTooManyRequests();
    $this->postJson('/support/widget/chat/start', [])->assertTooManyRequests();
    expect(Ticket::count())->toBe(0);
});

it('limits guest reads across token changes and transports', function () {
    config(['escalated.guest_rate_limits.requests_per_minute' => 2]);
    $this->getJson('/support/guest/'.str_repeat('a', 64))->assertNotFound();
    $this->getJson('/support/api/v1/mobile/guest/tickets/'.str_repeat('b', 64))->assertNotFound();
    $this->getJson('/support/guest/'.str_repeat('c', 64))->assertTooManyRequests();
    $this->getJson('/support/widget/config')->assertTooManyRequests();
});

it('limits reply and rating routes even when the capability does not resolve', function (string $path) {
    config(['escalated.guest_rate_limits.replies_per_minute' => 2]);
    $this->postJson($path, ['rating' => 5, 'body' => 'Reply'])->assertNotFound();
    $this->postJson($path, ['rating' => 5, 'body' => 'Reply'])->assertNotFound();
    $this->postJson($path, [])->assertTooManyRequests()->assertHeader('Retry-After');
})->with([
    'browser reply' => '/support/guest/'.str_repeat('a', 64).'/reply',
    'browser rating' => '/support/guest/'.str_repeat('a', 64).'/rate',
    'mobile reply' => '/support/api/v1/mobile/guest/tickets/'.str_repeat('a', 64).'/replies',
    'chat message' => '/support/widget/chat/missing/message',
    'chat rating' => '/support/widget/chat/missing/rate',
]);

it('allows another client IP and restores access after the window expires', function () {
    config(['escalated.guest_rate_limits.submissions_per_minute' => 1]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
    $this->postJson('/support/guest', [])->assertUnprocessable();
    $this->postJson('/support/guest', [])->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2']);
    $this->postJson('/support/guest', [])->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
    $this->travel(61)->seconds();
    $this->postJson('/support/guest', [])->assertUnprocessable();
});

it('keeps a positive limit when a host misconfigures zero', function () {
    config(['escalated.guest_rate_limits.submissions_per_minute' => 0]);
    $this->postJson('/support/guest', [])->assertUnprocessable();
    $this->postJson('/support/guest', [])->assertTooManyRequests();
});

it('rejects the sixth guest ticket in a minute by default', function (string $path) {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson($path, [])->assertUnprocessable();
    }
    $this->postJson($path, [])->assertTooManyRequests()->assertHeader('Retry-After');
})->with([
    'browser' => '/support/guest',
    'widget' => '/support/widget/tickets',
    'mobile' => '/support/api/v1/mobile/guest/tickets',
]);

it('rejects guest replies over the default per-minute limit, counting wrong-token attempts', function () {
    $path = '/support/guest/'.str_repeat('a', 64).'/reply';
    for ($i = 0; $i < 30; $i++) {
        $this->postJson($path, ['body' => 'Reply'])->assertNotFound();
    }
    $this->postJson($path, ['body' => 'Reply'])->assertTooManyRequests()->assertHeader('Retry-After');
});

it('never throttles guest endpoints when guest rate limiting is disabled', function () {
    config([
        'escalated.guest_rate_limits.enabled' => false,
        'escalated.guest_rate_limits.requests_per_minute' => 1,
        'escalated.guest_rate_limits.submissions_per_minute' => 1,
        'escalated.guest_rate_limits.replies_per_minute' => 1,
    ]);
    for ($i = 0; $i < 4; $i++) {
        $this->postJson('/support/guest', [])->assertUnprocessable();
        $this->postJson('/support/guest/'.str_repeat('a', 64).'/reply', ['body' => 'Reply'])->assertNotFound();
        $this->getJson('/support/widget/config')->assertOk();
    }
});

it('counts one IPv6 network as one client', function (string $path) {
    config(['escalated.guest_rate_limits.submissions_per_minute' => 1, 'escalated.api.rate_limit' => 1]);
    $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson($path, []);

    $from('2001:db8:1:2::1')->assertUnprocessable();
    $from('2001:db8:1:2:ffff::9')->assertTooManyRequests();
    $from('2001:db8:1:3::1')->assertUnprocessable();
})->with([
    'guest routes' => '/support/guest',
    'customer API' => '/support/api/v1/mobile/auth/login',
]);

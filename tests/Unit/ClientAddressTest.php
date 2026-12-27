<?php

use Escalated\Laravel\Support\ClientAddress;

it('keys a client on its IPv4 address or its IPv6 /64', function (?string $ip, string $key) {
    expect(ClientAddress::key($ip))->toBe($key);
})->with([
    'IPv4' => ['192.0.2.1', '192.0.2.1'],
    'IPv4-mapped IPv6' => ['::ffff:192.0.2.1', '192.0.2.1'],
    'IPv6' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'],
    'same IPv6 network' => ['2001:DB8:1:2::1', '2001:db8:1:2::/64'],
    'none' => [null, ''],
]);

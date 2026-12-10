<?php

use Escalated\Laravel\Mail\MessageIdUtil;

it('builds an agent Reply-To bound to the ticket and the user', function () {
    $address = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'support.example.com');
    $expectedMac = substr(hash_hmac('sha256', '42|7|agent', 'secret'), 0, 16);

    expect($address)->toBe("reply+42.a7.{$expectedMac}@support.example.com")
        ->and(MessageIdUtil::verifyAgentReplyTo($address, 'secret'))->toBe([42, '7'])
        ->and(MessageIdUtil::isAgentReplyTo($address))->toBeTrue();
});

it('accepts UUID and ULID user ids and keeps their spelling', function (string $userId) {
    $address = MessageIdUtil::buildAgentReplyTo(5, $userId, 'secret', 'd.test');

    expect(MessageIdUtil::verifyAgentReplyTo($address, 'secret'))->toBe([5, $userId]);
})->with(['uuid' => ['9b2f3c1e-2d4a-4b8e-9f00-1a2b3c4d5e6f'], 'ulid' => ['01HZX3M4N5P6Q7R8S9T0VWXYZA']]);

it('refuses a user id that cannot be written into an address', function () {
    expect(MessageIdUtil::buildAgentReplyTo(5, 'a.b@c', 'secret', 'd.test'))->toBeNull();
});

it('rejects a tampered or re-pointed agent Reply-To', function () {
    $address = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');
    $mac = substr(explode('@', $address)[0], -16);

    expect(MessageIdUtil::verifyAgentReplyTo("reply+42.a8.{$mac}@d.test", 'secret'))->toBeNull()
        ->and(MessageIdUtil::verifyAgentReplyTo("reply+43.a7.{$mac}@d.test", 'secret'))->toBeNull()
        ->and(MessageIdUtil::verifyAgentReplyTo('reply+42.a7.0000000000000000@d.test', 'secret'))->toBeNull()
        ->and(MessageIdUtil::verifyAgentReplyTo($address, 'other-secret'))->toBeNull()
        ->and(MessageIdUtil::verifyAgentReplyTo($address, ''))->toBeNull()
        // Shortened MACs are not accepted.
        ->and(MessageIdUtil::verifyAgentReplyTo('reply+42.a7.'.substr($mac, 0, 8).'@d.test', 'secret'))->toBeNull();
});

it('accepts an upper-cased MAC, as some servers change case', function () {
    $address = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');

    expect(MessageIdUtil::verifyAgentReplyTo(strtoupper($address), 'secret'))->toBe([42, '7']);
});

it('keeps the requester format and the agent format apart', function () {
    $requester = MessageIdUtil::buildReplyTo(42, 'secret', 'd.test');
    $agent = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');

    expect(MessageIdUtil::isAgentReplyTo($requester))->toBeFalse()
        ->and(MessageIdUtil::verifyAgentReplyTo($requester, 'secret'))->toBeNull()
        ->and(MessageIdUtil::verifyReplyTo($agent, 'secret'))->toBeNull()
        ->and(MessageIdUtil::verifyReplyTo($requester, 'secret'))->toBe(42);
});

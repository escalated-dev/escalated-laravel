<?php

use Escalated\Laravel\Mail\AddressParser;

it('reads the one sender of a From header', function (string $header, string $email, string $name) {
    expect(AddressParser::sender($header))->toBe(['email' => $email, 'name' => $name]);
})->with([
    'bare address' => ['jane@example.com', 'jane@example.com', ''],
    'bracketed only' => ['<jane@example.com>', 'jane@example.com', ''],
    'name' => ['Jane Doe <jane@example.com>', 'jane@example.com', 'Jane Doe'],
    'quoted name' => ['"Doe, Jane" <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
    'escaped quote in name' => ['"Jane \"JD\" Doe" <jane@example.com>', 'jane@example.com', 'Jane "JD" Doe'],
    'unquoted comma in name' => ['Doe, Jane <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
    'folded' => ["Jane\r\n Doe\r\n\t<jane@example.com>", 'jane@example.com', 'Jane Doe'],
    'encoded name' => ['=?UTF-8?Q?J=C3=BCrgen?= <j@example.com>', 'j@example.com', '=?UTF-8?Q?J=C3=BCrgen?='],
    'decoded name' => ['Jürgen Müller <j@example.com>', 'j@example.com', 'Jürgen Müller'],
    'address as the name' => ['jane@example.com <jane@example.com>', 'jane@example.com', 'jane@example.com'],
    'address inside a quoted name' => ['"<other@example.org>" <jane@example.com>', 'jane@example.com', '<other@example.org>'],
    'address inside a comment' => ['(<other@example.org>) jane@example.com', 'jane@example.com', ''],
    'nested comment' => ['Jane (a (b) <other@example.org>) <jane@example.com>', 'jane@example.com', 'Jane'],
    'unclosed quote' => ['Jane "JD <jane@example.com>', 'jane@example.com', 'Jane "JD'],
    'unclosed comment' => ['Jane :( <jane@example.com>', 'jane@example.com', 'Jane :('],
    'quoted local part' => ['"<other@example.org>"@example.com', '"<other@example.org>"@example.com', ''],
]);

it('names no sender when the From header has more than one mailbox', function (string $header) {
    expect(AddressParser::sender($header))->toBe(['email' => '', 'name' => $header]);
})->with([
    'a list' => 'a@example.com, b@example.org',
    'a list with names' => 'A <a@example.com>, B <b@example.org>',
    'two bracketed addresses' => '<a@example.com> <b@example.org>',
    'an address after the brackets' => '<a@example.com> b@example.org',
    'no address' => 'Jane Doe',
    'not one address' => 'a@example.com b@example.org',
]);

it('takes the first address of a recipient list', function (string $header, string $email) {
    expect(AddressParser::firstEmail($header))->toBe($email);
})->with([
    ['support@example.com, sales@example.com', 'support@example.com'],
    ['"Support, EU" <support@example.com>; x@example.com', 'support@example.com'],
    ['Team: support@example.com, x@example.com;', 'support@example.com'],
    ['reply+12.deadbeef@example.com', 'reply+12.deadbeef@example.com'],
    ['', ''],
]);

it('reads a very long header in linear time', function (string $header) {
    $start = microtime(true);
    AddressParser::sender($header);

    expect(microtime(true) - $start)->toBeLessThan(2.0);
})->with([
    fn () => 'a'.str_repeat(' ', 300000).'x<',
    fn () => str_repeat('<', 300000),
    fn () => str_repeat('(', 300000),
    fn () => str_repeat('"', 300001),
    fn () => str_repeat('a,', 150000),
    fn () => str_repeat('a@b,', 75000),
]);

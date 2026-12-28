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
    'escaped quote in a bracketed local part' => ['Jane <"a\"b"@example.org>', '"a\"b"@example.org', 'Jane'],
    'escaped quote and bracket in a bracketed local part' => ['Jane <"a\">b"@example.org>', '"a\">b"@example.org', 'Jane'],
    'at sign in a quoted name with a comma' => ['"Jane @ Acme, Inc" <jane@example.com>', 'jane@example.com', 'Jane @ Acme, Inc'],
    'at sign in an unquoted name' => ['Jane @ Acme <jane@example.com>', 'jane@example.com', 'Jane @ Acme'],
    'comment after the address' => ['jane@example.com (Doe, Jane)', 'jane@example.com', ''],
    'comma in a comment inside a name' => ['Jane (Sales, EU) <jane@example.com>', 'jane@example.com', 'Jane'],
    'trailing comma' => ['jane@example.com, ', 'jane@example.com', ''],
    'group of one' => ['Team: jane@example.com;', 'jane@example.com', ''],
    'group of one, quoted name with an at sign' => ['"Team @ Acme": jane@example.com;', 'jane@example.com', ''],
    'quoted local part' => ['"<other@example.org>"@example.com', '"<other@example.org>"@example.com', ''],
]);

it('names no sender when the From header has more than one mailbox', function (string $header) {
    expect(AddressParser::sender($header))->toBe(['email' => '', 'name' => $header]);
})->with([
    'a list' => 'a@example.com, b@example.org',
    'a list with names' => 'A <a@example.com>, B <b@example.org>',
    'two bracketed addresses' => '<a@example.com> <b@example.org>',
    'an address after the brackets' => '<a@example.com> b@example.org',
    'spaces around the at sign, second' => 'a@example.com, b @ example.org',
    'spaces around the at sign, first' => 'b @ example.org, a@example.com',
    'space before the at sign' => 'a@example.com, b @example.org',
    'space after the at sign' => 'a@example.com, b@ example.org',
    'spaces around the at sign, bracketed' => 'A <a@example.com>, B <b @ example.org>',
    'spaces around the dots' => 'a@example.com, b@example . org',
    'semicolon between them' => 'b @ example.org; a@example.com',
    'comments around the at sign' => 'a@example.com, b (x) @ (y) example.org',
    'comment inside the brackets' => 'A <a@example.com>, <b(x)@example.org>',
    'unclosed comment' => 'a@example.com (x, b@example.org',
    'unclosed bracket' => 'a@example.com, B <b@example.org',
    'group' => 'Team: a@example.com, b@example.org;',
    'group with spaces around the at sign' => 'Team: a@example.com, b @ example.org;',
    'address before a group' => 'b @ example.org, Team: a@example.com;',
    'address in front of a colon' => 'b@example.org: a@example.com',
    'address literal' => 'a@example.com, b@[IPv6:2001:db8::1]',
    'quoted local parts' => '"a"@example.com, "b, c"@example.org',
    'quoted local part with spaces around the at sign' => 'a@example.com, "b" @ example.org',
    'quoted local part after a name' => 'Jane <a@example.com>, "b\"c" @ example.org',
    'no address' => 'Jane Doe',
    'not one address' => 'a@example.com b@example.org',
]);

it('takes the first address of a recipient list', function (string $header, string $email) {
    expect(AddressParser::firstEmail($header))->toBe($email);
})->with([
    ['support@example.com, sales@example.com', 'support@example.com'],
    ['"Support, EU" <support@example.com>; x@example.com', 'support@example.com'],
    ['Support @ Acme, EU <support@example.com>', 'support@example.com'],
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
    fn () => 'a@'.str_repeat(':', 300000),
    fn () => '<"'.str_repeat('\\', 300000),
]);

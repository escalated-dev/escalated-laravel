<?php

namespace Escalated\Laravel\Mail\Adapters;

/*
 * The php-imap functions the adapter calls, answered from
 * $GLOBALS['imapAnswers']. They live in the adapter's namespace, so they are
 * used whether or not the extension is loaded.
 */
defined(__NAMESPACE__.'\SA_UIDVALIDITY') || define(__NAMESPACE__.'\SA_UIDVALIDITY', 16);

function imap_uid(mixed $connection, int $messageNum): int|false
{
    return $GLOBALS['imapAnswers']['uid'];
}

function imap_check(mixed $connection): object|false
{
    return (object) ['Mailbox' => '{imap.example.com:993/imap/ssl}INBOX'];
}

function imap_status(mixed $connection, string $mailbox, int $flags): object|false
{
    return $GLOBALS['imapAnswers']['status'];
}

function imap_mime_header_decode(string $string): array
{
    return [(object) ['charset' => 'default', 'text' => $string]];
}

afterEach(function () {
    unset($GLOBALS['imapAnswers']);
});

it('names a mailbox message by its UID and UIDVALIDITY', function (int|false $uid, object|false $status, ?string $expected) {
    $GLOBALS['imapAnswers'] = ['uid' => $uid, 'status' => $status];

    $id = (fn () => $this->mailboxId(true, 3))->call(new ImapAdapter);

    expect($id)->toBe($expected);
})->with([
    'both' => [42, (object) ['uidvalidity' => 1700000000], 'IMAP UID 42, UIDVALIDITY 1700000000'],
    'no UIDVALIDITY' => [42, false, 'IMAP UID 42'],
    'no UID' => [false, false, null],
]);

it('takes the sender only from a From header with one mailbox', function (array $header, array $expected) {
    $sender = (fn () => $this->sender((object) $header))->call(new ImapAdapter);

    expect($sender)->toBe($expected);
})->with([
    'one' => fn () => [
        ['from' => [(object) ['mailbox' => 'jane', 'host' => 'example.org', 'personal' => 'Doe, Jane']], 'fromaddress' => '"Doe, Jane" <jane@example.org>'],
        ['email' => 'jane@example.org', 'name' => 'Doe, Jane'],
    ],
    'several' => fn () => [
        ['from' => [(object) ['mailbox' => 'jane', 'host' => 'example.org'], (object) ['mailbox' => 'bob', 'host' => 'example.com']], 'fromaddress' => 'jane@example.org, bob@example.com'],
        ['email' => '', 'name' => 'jane@example.org, bob@example.com'],
    ],
    'none' => fn () => [[], ['email' => '', 'name' => null]],
]);

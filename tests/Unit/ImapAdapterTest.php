<?php

namespace Escalated\Laravel\Mail\Adapters;

/*
 * The php-imap functions the adapter calls, answered from
 * $GLOBALS['imapAnswers']. They live in the adapter's namespace, so they are
 * used whether or not the extension is loaded.
 */
foreach (['SA_UIDVALIDITY' => 16, 'FT_UID' => 1, 'FT_PEEK' => 2, 'SE_UID' => 1, 'ST_UID' => 1] as $constant => $value) {
    defined(__NAMESPACE__.'\\'.$constant) || define(__NAMESPACE__.'\\'.$constant, $value);
}

/** The UID a call means: the number itself with the UID flag, else the message now at that position. */
function meantUid(int|string $number, int $flags): ?int
{
    return $flags & 1 ? (int) $number : (array_keys($GLOBALS['imapAnswers']['messages'])[(int) $number - 1] ?? null);
}

function imap_open(string $mailbox, string $username, string $password): object
{
    return (object) [];
}

function imap_close(mixed $connection): bool
{
    return true;
}

function imap_search(mixed $connection, string $criteria, int $flags = 0): array|false
{
    $uids = array_keys($GLOBALS['imapAnswers']['messages']);

    return $flags & 1 ? $uids : range(1, count($uids));
}

function imap_msgno(mixed $connection, int $uid): int
{
    $position = array_search($uid, array_keys($GLOBALS['imapAnswers']['messages']), true);

    return $position === false ? 0 : $position + 1;
}

function imap_headerinfo(mixed $connection, int $number): object|false
{
    return (object) ['message_id' => '<'.meantUid($number, 0).'@example.org>'];
}

function imap_fetch_overview(mixed $connection, string $sequence, int $flags = 0): array|false
{
    return $GLOBALS['imapAnswers']['overview'] ?? [(object) ['subject' => $GLOBALS['imapAnswers']['messages'][meantUid($sequence, $flags)] ?? null]];
}

function imap_fetchheader(mixed $connection, int $number, int $flags = 0): string|false
{
    return $GLOBALS['imapAnswers']['header'] ?? 'X-Uid: '.meantUid($number, $flags)."\r\n";
}

function imap_fetchstructure(mixed $connection, int $number, int $flags = 0): object|false
{
    return $GLOBALS['imapAnswers']['structure'] ?? (object) ['type' => 0, 'subtype' => 'PLAIN'];
}

function imap_fetchbody(mixed $connection, int $number, string $section, int $flags = 0): string|false
{
    return $GLOBALS['imapAnswers']['parts'][$section];
}

function imap_body(mixed $connection, int $number, int $flags = 0): string|false
{
    return $GLOBALS['imapAnswers']['body'] ?? 'Body '.meantUid($number, $flags);
}

function imap_setflag_full(mixed $connection, string $sequence, string $flag, int $options = 0): bool
{
    $GLOBALS['imapAnswers']['seen'][] = meantUid($sequence, $options);

    return true;
}

function imap_check(mixed $connection): object|false
{
    // The first check brings the news that another client removed the oldest message.
    unset($GLOBALS['imapAnswers']['messages'][$GLOBALS['imapAnswers']['removed'] ?? null]);

    return (object) ['Mailbox' => '{imap.example.com:993/imap/ssl}INBOX'];
}

function imap_status(mixed $connection, string $mailbox, int $flags): object|false
{
    $GLOBALS['imapAnswers']['statusCalls'] = ($GLOBALS['imapAnswers']['statusCalls'] ?? 0) + 1;

    return is_callable($GLOBALS['imapAnswers']['status']) ? $GLOBALS['imapAnswers']['status']() : $GLOBALS['imapAnswers']['status'];
}

function imap_mime_header_decode(string $string): array
{
    return [(object) ['charset' => 'default', 'text' => $string]];
}

afterEach(function () {
    unset($GLOBALS['imapAnswers']);
});

it('reads the UIDVALIDITY of the mailbox', function (mixed $status, ?int $expected) {
    $GLOBALS['imapAnswers'] = ['status' => $status];

    $validity = (fn () => $this->uidValidity(true))->call(new ImapAdapter);

    expect($validity)->toBe($expected);
})->with([
    'given' => [(object) ['uidvalidity' => 1700000000], 1700000000],
    'not given' => [false, null],
    'status lookup fails' => [fn () => throw new \ErrorException('imap_status(): connection lost'), null],
]);

it('reads and marks the same messages when another client removes one meanwhile', function () {
    config(['escalated.inbound_email.imap' => ['host' => 'imap.example.com', 'username' => 'support', 'password' => 'secret']]);
    $GLOBALS['imapAnswers'] = [
        'messages' => [10 => 'Old', 11 => 'First', 12 => 'Second', 13 => 'Third'],
        'removed' => 10,
        'status' => (object) ['uidvalidity' => 7],
        'seen' => [],
    ];

    $read = [];
    (new ImapAdapter)->poll(function ($message, $error, $id) use (&$read) {
        $read[] = [$id, $message?->subject, $message?->bodyText, $message?->headers['X-Uid'] ?? null, $message?->messageId, $error?->getMessage()];

        return true;
    });

    expect($read)->toBe([
        ['IMAP UID 10, UIDVALIDITY 7', null, null, null, null, 'The message has no readable header.'],
        ['IMAP UID 11, UIDVALIDITY 7', 'First', 'Body 11', '11', '<11@example.org>', null],
        ['IMAP UID 12, UIDVALIDITY 7', 'Second', 'Body 12', '12', '<12@example.org>', null],
        ['IMAP UID 13, UIDVALIDITY 7', 'Third', 'Body 13', '13', '<13@example.org>', null],
    ])->and($GLOBALS['imapAnswers']['seen'])->toBe([10, 11, 12, 13])
        ->and($GLOBALS['imapAnswers']['statusCalls'])->toBe(1);
});

it('hands over a message it could not download completely as unreadable', function (array $answers) {
    config(['escalated.inbound_email.imap' => ['host' => 'imap.example.com', 'username' => 'support', 'password' => 'secret']]);
    $GLOBALS['imapAnswers'] = ['messages' => [11 => 'First'], 'status' => false, ...$answers];

    $read = [];
    (new ImapAdapter)->poll(function ($message, $error, $id) use (&$read) {
        $read[] = [$id, $message, $error?->getMessage()];

        return false;
    });

    expect($read)->toBe([['IMAP UID 11', null, 'The message could not be downloaded completely.']]);
})->with([
    'overview' => [['overview' => false]],
    'header' => [['header' => false]],
    'structure' => [['structure' => false]],
    'body' => [['body' => false]],
    'attachment' => [['parts' => ['1' => 'Hello', '2' => false], 'structure' => (object) ['parts' => [
        (object) ['type' => 0, 'subtype' => 'PLAIN'],
        (object) ['type' => 3, 'subtype' => 'PDF', 'disposition' => 'attachment', 'dparameters' => [(object) ['attribute' => 'filename', 'value' => 'a.pdf']]],
    ]]]],
]);

it('reads a message with an empty body', function () {
    config(['escalated.inbound_email.imap' => ['host' => 'imap.example.com', 'username' => 'support', 'password' => 'secret']]);
    $GLOBALS['imapAnswers'] = ['messages' => [11 => 'First'], 'status' => false, 'body' => '', 'seen' => []];

    $messages = (new ImapAdapter)->fetchMessages();

    expect($messages)->toHaveCount(1)->and($messages[0]->bodyText)->toBe('');
});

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

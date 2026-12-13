<?php

use Escalated\Laravel\Mail\Adapters\ImapAdapter;
use Escalated\Laravel\Mail\Adapters\MailgunAdapter;
use Escalated\Laravel\Mail\Adapters\PostmarkAdapter;
use Escalated\Laravel\Mail\Adapters\SesAdapter;
use Escalated\Laravel\Mail\SenderAuthentication;
use Illuminate\Http\Request;

const GOOGLE_RESULTS = 'mx.google.com; dkim=pass header.i=@example.com header.s=s1 header.b=abc; '
    .'spf=pass (google.com: domain of dana@example.com designates 192.0.2.1 as permitted sender) smtp.mailfrom=dana@example.com; '
    .'dmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from=example.com';

it('parses an Authentication-Results header', function () {
    $result = SenderAuthentication::fromAuthenticationResults(GOOGLE_RESULTS);

    expect($result)->toMatchArray([
        'source' => 'authentication-results',
        'authserv_id' => 'mx.google.com',
        'spf' => 'pass',
        'spf_domain' => 'example.com',
        'dkim' => 'pass',
        'dkim_domains' => ['example.com'],
        'dmarc' => 'pass',
        'dmarc_domain' => 'example.com',
    ]);
});

it('passes when DMARC passes for the From domain', function () {
    $result = SenderAuthentication::fromAuthenticationResults(GOOGLE_RESULTS);

    expect(SenderAuthentication::passes($result, 'example.com', ['mx.google.com']))->toBeTrue()
        ->and(SenderAuthentication::passes($result, 'other.test', ['mx.google.com']))->toBeFalse();
});

it('passes without DMARC only when SPF and DKIM both pass aligned', function (string $header, bool $passes) {
    expect(SenderAuthentication::passes(SenderAuthentication::fromAuthenticationResults($header), 'example.com', ['mx.test']))->toBe($passes);
})->with([
    'both aligned' => ['mx.test; spf=pass smtp.mailfrom=bounce.example.com; dkim=pass header.d=example.com; dmarc=none', true],
    'dkim for another domain' => ['mx.test; spf=pass smtp.mailfrom=example.com; dkim=pass header.d=esp.test; dmarc=none', false],
    'spf for another domain' => ['mx.test; spf=pass smtp.mailfrom=esp.test; dkim=pass header.d=example.com', false],
    'spf softfail' => ['mx.test; spf=softfail smtp.mailfrom=example.com; dkim=pass header.d=example.com', false],
    'no dkim' => ['mx.test; spf=pass smtp.mailfrom=example.com', false],
    'dmarc fail' => ['mx.test; spf=fail smtp.mailfrom=example.com; dkim=fail header.d=example.com; dmarc=fail header.from=example.com', false],
    'one of two signatures passes' => ['mx.test; dkim=fail header.d=esp.test; dkim=pass header.d=example.com; spf=pass smtp.mailfrom=example.com', true],
    'look-alike domain' => ['mx.test; spf=pass smtp.mailfrom=notexample.com; dkim=pass header.d=notexample.com', false],
]);

it('fails closed without results', function () {
    expect(SenderAuthentication::evaluate(null, 'example.com', ['mx.google.com']))->toBe(SenderAuthentication::RESULT_FAIL)
        ->and(SenderAuthentication::evaluate(null, 'example.com'))->toBe(SenderAuthentication::RESULT_NOT_CONFIGURED)
        ->and(SenderAuthentication::fromAuthenticationResults(''))->toBeNull();
});

it('trusts an Authentication-Results header only from a configured authserv-id', function () {
    $result = SenderAuthentication::fromAuthenticationResults(GOOGLE_RESULTS);

    // No list: nothing says the header is our own server's, so it never passes.
    expect(SenderAuthentication::evaluate($result, 'example.com'))->toBe(SenderAuthentication::RESULT_NOT_CONFIGURED)
        ->and(SenderAuthentication::passes($result, 'example.com'))->toBeFalse()
        // Listed, but this header names another server.
        ->and(SenderAuthentication::evaluate($result, 'example.com', ['mx.example.net']))->toBe(SenderAuthentication::RESULT_FAIL)
        ->and(SenderAuthentication::evaluate($result, 'example.com', ['mx.example.net', 'mx.google.com']))->toBe(SenderAuthentication::RESULT_PASS);
});

it('uses SES verdicts without a trusted authserv-id', function () {
    $pass = SenderAuthentication::fromSesReceipt(['dmarcVerdict' => ['status' => 'PASS']], 'dana@example.com');
    $fail = SenderAuthentication::fromSesReceipt(['dmarcVerdict' => ['status' => 'FAIL']], 'dana@example.com');

    expect(SenderAuthentication::evaluate($pass, 'example.com'))->toBe(SenderAuthentication::RESULT_PASS)
        ->and(SenderAuthentication::evaluate($fail, 'example.com'))->toBe(SenderAuthentication::RESULT_FAIL);
});

it('reads SES receipt verdicts', function () {
    $result = SenderAuthentication::fromSesReceipt(
        ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'FAIL']],
        'bounce@example.com',
        ['v=1; a=rsa-sha256; d=example.com; s=s1; b=abc'],
    );

    expect($result)->toMatchArray(['source' => 'ses', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'fail', 'spf_domain' => 'example.com', 'dkim_domains' => ['example.com']])
        ->and(SenderAuthentication::passes($result, 'example.com'))->toBeTrue();
});

it('does not guess the SES DKIM domain when several signatures are present', function () {
    $result = SenderAuthentication::fromSesReceipt(
        ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'GRAY']],
        'bounce@example.com',
        ['v=1; d=example.com; b=a', 'v=1; d=esp.test; b=b'],
    );

    expect($result['dkim_domains'])->toBe([])
        ->and(SenderAuthentication::passes($result, 'example.com'))->toBeFalse();
});

it('trusts only the first Authentication-Results header in each adapter', function () {
    $forged = 'attacker.test; dmarc=pass header.from=example.com';
    $real = 'mx.receiver.test; dmarc=fail header.from=example.com';

    $postmark = (new PostmarkAdapter)->parseRequest(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
        'FromFull' => ['Email' => 'dana@example.com'], 'ToFull' => [['Email' => 'support@d.test']], 'Subject' => 'x', 'TextBody' => 'x',
        'Headers' => [['Name' => 'Authentication-Results', 'Value' => $real], ['Name' => 'Authentication-Results', 'Value' => $forged]],
    ])));

    $mailgun = (new MailgunAdapter)->parseRequest(Request::create('/', 'POST', [
        'from' => 'dana@example.com', 'recipient' => 'support@d.test', 'subject' => 'x', 'body-plain' => 'x',
        'message-headers' => json_encode([['Authentication-Results', $real], ['Authentication-Results', $forged]]),
    ]));

    $imap = (new ImapAdapter)->authentication("Authentication-Results: mx.receiver.test;\r\n\tdmarc=fail header.from=example.com\r\nAuthentication-Results: {$forged}\r\nSubject: x\r\n");

    foreach ([$postmark->authentication, $mailgun->authentication, $imap] as $result) {
        expect($result['dmarc'])->toBe('fail')
            ->and($result['authserv_id'])->toBe('mx.receiver.test');
    }
});

it('reports missing SES verdicts even when header-based mail has a trusted server', function () {
    $message = ['mail' => ['source' => 'dana@example.com'], 'receipt' => []];
    $parsed = (new SesAdapter)->parseRequest(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
        'Type' => 'Notification', 'Message' => json_encode($message),
    ])));

    expect(SenderAuthentication::evaluate($parsed->authentication, 'example.com', ['mx.example.com']))
        ->toBe(SenderAuthentication::RESULT_NOT_CONFIGURED);
});

it('reads SES verdicts from a notification and ignores headers inside the message', function () {
    $message = json_encode([
        'mail' => [
            'source' => 'dana@example.com',
            'destination' => ['support@d.test'],
            'headers' => [['name' => 'Authentication-Results', 'value' => 'attacker.test; dmarc=pass header.from=example.com']],
            'commonHeaders' => ['from' => ['dana@example.com'], 'to' => ['support@d.test'], 'subject' => 'x'],
        ],
        'receipt' => ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'FAIL'], 'dmarcVerdict' => ['status' => 'FAIL']],
    ]);

    $parsed = (new SesAdapter)->parseRequest(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
        'Type' => 'Notification', 'Message' => $message,
    ])));

    expect($parsed->authentication)->toMatchArray(['source' => 'ses', 'dmarc' => 'fail', 'dkim' => 'fail', 'spf' => 'pass']);
});

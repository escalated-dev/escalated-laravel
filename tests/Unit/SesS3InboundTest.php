<?php

use Escalated\Laravel\Mail\Adapters\SesAdapter;
use Escalated\Laravel\Mail\S3ObjectFetcher;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/*
 * SES receipt rules that store mail in S3 and notify SNS: the adapter reads
 * the message from the configured bucket with a SigV4-signed GET.
 */

function sesS3Notification(array $action, ?string $content = null): Request
{
    $message = [
        'mail' => [
            'source' => 'sam@customer.test',
            'destination' => ['support@example.com'],
            'commonHeaders' => [
                'from' => ['Sam <sam@customer.test>'],
                'to' => ['support@example.com'],
                'subject' => 'Photos of the damage',
                'messageId' => '<big-1@customer.test>',
            ],
            'headers' => [],
        ],
        'receipt' => ['action' => $action],
    ];
    if ($content !== null) {
        $message['content'] = $content;
    }

    return Request::create('/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
        'Type' => 'Notification',
        'Message' => json_encode($message),
    ]));
}

function rawMimeWithAttachment(): string
{
    return implode("\r\n", [
        'From: Sam <sam@customer.test>',
        'Subject: Photos of the damage',
        'Content-Type: multipart/mixed; boundary="b1"',
        '',
        '--b1',
        'Content-Type: text/plain',
        '',
        'Three photos attached.',
        '--b1',
        'Content-Type: image/jpeg',
        'Content-Disposition: attachment; filename="box.jpg"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode(str_repeat('x', 200000)),
        '--b1--',
    ]);
}

const S3_ACTION = [
    'type' => 'S3',
    'topicArn' => 'arn:aws:sns:us-east-1:123456789012:ses-inbound',
    'bucketName' => 'acme-inbound-mail',
    'objectKeyPrefix' => 'mail/',
    'objectKey' => 'mail/o3vrnil0e2ic28trm7dfhrc2v0clambda4nbp0g1',
];

beforeEach(function () {
    config([
        'escalated.inbound_email.ses.region' => 'us-east-1',
        'escalated.inbound_email.ses.s3_key' => 'AKIDEXAMPLE',
        'escalated.inbound_email.ses.s3_secret' => 'secret',
        'escalated.inbound_email.ses.s3_session_token' => null,
    ]);
});

it('signs requests exactly as the AWS Signature Version 4 example for GET Object', function () {
    // docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html, "Example: GET Object".
    $fetcher = new S3ObjectFetcher('us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');

    $headers = $fetcher->signedHeaders('GET', 'examplebucket.s3.amazonaws.com', '/test.txt',
        new DateTimeImmutable('2013-05-24T00:00:00Z'), ['Range' => 'bytes=0-9']);

    expect($headers['authorization'])->toBe('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
        .'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,'
        .'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41');
});

it('signs the session token when there is one', function () {
    $fetcher = new S3ObjectFetcher('eu-west-1', 'AKID', 'secret', 'token-123');

    $headers = $fetcher->signedHeaders('GET', 'b.s3.eu-west-1.amazonaws.com', '/k', new DateTimeImmutable('2026-12-09T10:00:00Z'));

    expect($headers['x-amz-security-token'])->toBe('token-123')
        ->and($headers['authorization'])->toContain('SignedHeaders=host;x-amz-content-sha256;x-amz-date;x-amz-security-token');
});

it('addresses objects virtual-hosted, or by path for dotted bucket names', function () {
    $fetcher = new S3ObjectFetcher('us-east-1', 'k', 's');

    expect($fetcher->location('acme-inbound', 'mail/a b+c'))->toBe(['acme-inbound.s3.us-east-1.amazonaws.com', '/mail/a%20b%2Bc'])
        ->and($fetcher->location('mail.acme.com', 'x'))->toBe(['s3.us-east-1.amazonaws.com', '/mail.acme.com/x']);
});

it('preserves significant leading slashes in object keys', function () {
    $fetcher = new S3ObjectFetcher('us-east-1', 'k', 's');

    expect($fetcher->location('acme-inbound', '/mail/a+b')[1])->toBe('//mail/a%2Bb');
});

it('refuses redirects and never sends signed headers to a second destination', function () {
    Http::fakeSequence()
        ->push('', 307, ['Location' => 'https://other.example.test/mail'])
        ->push('message');

    expect(fn () => (new S3ObjectFetcher('us-east-1', 'k', 's', 'token'))->get('acme-inbound', 'mail'))
        ->toThrow(RuntimeException::class, 'HTTP 307');
    Http::assertSentCount(1);
});

it('rejects an incomplete or oversized stored message before ticket creation', function (int $status, string $body, array $headers) {
    Http::fake(['*' => Http::response($body, $status, $headers)]);
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail']);

    expect(fn () => (new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION)))
        ->toThrow(RuntimeException::class);
})->with([
    'empty object' => [200, '', []],
    'partial response' => [206, 'partial', []],
    'short read' => [200, 'partial', ['Content-Length' => '300']],
    'over limit' => [200, 'partial', ['Content-Length' => (string) (S3ObjectFetcher::MAX_BYTES + 1)]],
]);

it('rejects unusable object keys on the configured bucket before delivery', function (mixed $key) {
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail']);
    Http::fake(['*' => Http::response(rawMimeWithAttachment())]);
    $action = ['objectKey' => $key] + S3_ACTION;

    expect(fn () => (new SesAdapter)->parseRequest(sesS3Notification($action)))
        ->toThrow(RuntimeException::class, 'object key');
    Http::assertNothingSent();
})->with([null, '', 123, 'mail/../other', 'mail/./message']);

it('reads a message an S3 action stored, attachments included', function () {
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail']);
    Http::fake(['acme-inbound-mail.s3.us-east-1.amazonaws.com/*' => Http::response(rawMimeWithAttachment())]);

    $message = (new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION));

    expect($message->bodyText)->toBe('Three photos attached.')
        ->and($message->attachments)->toHaveCount(1)
        ->and($message->attachments[0]['filename'])->toBe('box.jpg')
        ->and($message->attachments[0]['size'])->toBe(200000);

    Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://acme-inbound-mail.s3.us-east-1.amazonaws.com/mail/o3vrnil0e2ic28trm7dfhrc2v0clambda4nbp0g1'
        && $request->method() === 'GET'
        // Through PSR-7: Laravel 11 and 12 look header names up case-sensitively.
        && str_starts_with($request->toPsrRequest()->getHeaderLine('Authorization'), 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/')
        && $request->toPsrRequest()->getHeaderLine('X-Amz-Date') !== '');
});

it('uses the S3 region when it differs from the SES region', function () {
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail', 'escalated.inbound_email.ses.s3_region' => 'eu-west-1']);
    Http::fake(['acme-inbound-mail.s3.eu-west-1.amazonaws.com/*' => Http::response(rawMimeWithAttachment())]);

    expect((new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION))->bodyText)->toBe('Three photos attached.');
});

it('keeps today\'s behaviour when no bucket is configured', function () {
    Http::fake();

    $message = (new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION));

    expect($message->bodyText)->toBeNull()->and($message->attachments)->toBe([]);
    Http::assertNothingSent();
});

it('does not read from a bucket other than the configured one', function () {
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail']);
    Http::fake();

    $message = (new SesAdapter)->parseRequest(sesS3Notification([...S3_ACTION, 'bucketName' => 'someone-elses-bucket']));

    expect($message->bodyText)->toBeNull();
    Http::assertNothingSent();
});

it('fails the webhook when S3 refuses, so SNS delivers it again', function () {
    config(['escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail']);
    Http::fake(['*' => Http::response('<Error><Code>AccessDenied</Code></Error>', 403)]);

    expect(fn () => (new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION)))
        ->toThrow(RuntimeException::class, 'HTTP 403');
});

it('fails clearly when a bucket is set without credentials', function () {
    config([
        'escalated.inbound_email.ses.s3_bucket' => 'acme-inbound-mail',
        'escalated.inbound_email.ses.s3_key' => null,
        'escalated.inbound_email.ses.s3_secret' => null,
    ]);
    Http::fake();

    expect(fn () => (new SesAdapter)->parseRequest(sesS3Notification(S3_ACTION)))
        ->toThrow(RuntimeException::class, 'no S3 credentials');
    Http::assertNothingSent();
});

it('decodes inline content from an SNS action with Base64 encoding', function () {
    $raw = "Content-Type: text/plain\r\n\r\nHello from SES.";

    $message = (new SesAdapter)->parseRequest(sesS3Notification(
        ['type' => 'SNS', 'topicArn' => 'arn:aws:sns:us-east-1:1:t', 'encoding' => 'BASE64'],
        base64_encode($raw),
    ));

    expect($message->bodyText)->toBe('Hello from SES.');
});

it('still reads inline UTF-8 content as before', function () {
    $message = (new SesAdapter)->parseRequest(sesS3Notification(
        ['type' => 'SNS', 'topicArn' => 'arn:aws:sns:us-east-1:1:t', 'encoding' => 'UTF8'],
        "Content-Type: text/plain\r\n\r\nPlain inline.",
    ));

    expect($message->bodyText)->toBe('Plain inline.');
});

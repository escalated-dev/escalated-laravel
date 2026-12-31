<?php

use Escalated\Laravel\Mail\Adapters\SesAdapter;
use Escalated\Laravel\Tests\Support\SamlIdp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/*
 * The SNS signature check with a real key: Amazon signs SignatureVersion 1
 * with SHA1 and SignatureVersion 2 with SHA256, over the same string.
 */

const SES_TEST_TOPIC = 'arn:aws:sns:us-east-1:123456789012:escalated-inbound';
const SES_TEST_CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';

function sesSignedRequest(string $privateKey, string $version, array $overrides = []): Request
{
    $payload = array_merge([
        'Type' => 'Notification',
        'MessageId' => 'b3a1f7c2-0000-4000-8000-000000000001',
        'TopicArn' => SES_TEST_TOPIC,
        'Subject' => 'Amazon SES Email Receipt Notification',
        'Message' => '{"mail":{"source":"agent@example.com"}}',
        'Timestamp' => '2026-12-11T12:00:00.000Z',
        'SignatureVersion' => $version,
        'SigningCertURL' => SES_TEST_CERT_URL,
    ], $overrides);

    $stringToSign = '';
    foreach (['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'] as $key) {
        $stringToSign .= "{$key}\n{$payload[$key]}\n";
    }
    openssl_sign($stringToSign, $signature, $privateKey, $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);
    $payload['Signature'] = base64_encode($signature);

    return Request::create('/support/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
}

beforeEach(function () {
    config(['escalated.inbound_email.ses.topic_arn' => SES_TEST_TOPIC]);
    [$this->privateKey, $this->certificate] = SamlIdp::keyPair();
    Http::fake([SES_TEST_CERT_URL => Http::response($this->certificate)]);
});

it('accepts a SignatureVersion 1 notification signed with SHA1', function () {
    expect((new SesAdapter)->verifyRequest(sesSignedRequest($this->privateKey, '1')))->toBeTrue();
});

it('accepts a SignatureVersion 2 notification signed with SHA256', function () {
    expect((new SesAdapter)->verifyRequest(sesSignedRequest($this->privateKey, '2')))->toBeTrue();
});

it('rejects a notification whose signature does not match its version', function () {
    $request = sesSignedRequest($this->privateKey, '2');
    $payload = $request->json()->all();
    $payload['SignatureVersion'] = '1';
    $tampered = Request::create('/support/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));

    expect((new SesAdapter)->verifyRequest($tampered))->toBeFalse();
});

it('rejects a notification whose message was changed after signing', function () {
    $request = sesSignedRequest($this->privateKey, '1');
    $payload = $request->json()->all();
    $payload['Message'] = '{"mail":{"source":"attacker@example.com"}}';
    $tampered = Request::create('/support/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));

    expect((new SesAdapter)->verifyRequest($tampered))->toBeFalse();
});

it('rejects an unknown SignatureVersion', function () {
    expect((new SesAdapter)->verifyRequest(sesSignedRequest($this->privateKey, '3')))->toBeFalse();
});

it('never fetches a signing certificate from a URL that is not plain https on Amazon SNS', function (string $url) {
    $request = sesSignedRequest($this->privateKey, '1', ['SigningCertURL' => $url]);

    expect((new SesAdapter)->verifyRequest($request))->toBeFalse();
    Http::assertNothingSent();
})->with([
    'look-alike host' => 'https://sns.us-east-1.amazonaws.com.evil.test/cert.pem',
    'plain http' => 'http://sns.us-east-1.amazonaws.com/cert.pem',
    'user info' => 'https://user@sns.us-east-1.amazonaws.com/cert.pem',
    'user and password' => 'https://user:pass@sns.us-east-1.amazonaws.com/cert.pem',
    'explicit port' => 'https://sns.us-east-1.amazonaws.com:8443/cert.pem',
    'upper-case scheme trick' => 'HTTPS://sns.us-east-1.amazonaws.com@evil.test/cert.pem',
]);

it('never confirms a subscription at a URL that is not plain https on Amazon SNS', function () {
    $payload = [
        'Type' => 'SubscriptionConfirmation',
        'TopicArn' => SES_TEST_TOPIC,
        'SubscribeURL' => 'https://user@sns.us-east-1.amazonaws.com:8443/?Action=ConfirmSubscription',
        'SigningCertURL' => SES_TEST_CERT_URL,
        'Signature' => base64_encode('x'),
    ];
    $request = Request::create('/support/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));

    (new SesAdapter)->parseRequest($request);

    Http::assertNothingSent();
});

it('rejects a signature for another topic whose text is cut into other fields', function () {
    // The owner of another topic can publish text that holds field names of
    // the signed string. Amazon's signature then also fits these fields.
    $signed = sesSignedRequest($this->privateKey, '2', [
        'TopicArn' => 'arn:aws:sns:us-east-1:999999999999:other',
        'Message' => "{}\nMessageId\nm\nTimestamp\nt\nTopicArn\n".SES_TEST_TOPIC."\nType\nz",
    ])->json()->all();
    $payload = array_merge($signed, [
        'Message' => '{}',
        'MessageId' => 'm',
        'Timestamp' => 't',
        'TopicArn' => SES_TEST_TOPIC,
        'Type' => "z\nMessageId\n{$signed['MessageId']}\nSubject\n{$signed['Subject']}\nTimestamp\n{$signed['Timestamp']}"
            ."\nTopicArn\n{$signed['TopicArn']}\nType\nNotification",
    ]);
    $request = Request::create('/support/inbound/ses', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));

    expect((new SesAdapter)->verifyRequest($request))->toBeFalse();
});

<?php

use Escalated\Laravel\EscalatedServiceProvider;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Tests\Support\SamlIdp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

const NEWSLETTER_TOPIC = 'arn:aws:sns:us-east-1:123456789012:newsletter-events';
const NEWSLETTER_CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';

beforeEach(function () {
    config(['escalated.enable_newsletters' => true]);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));

    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $contact = Contact::create(['email' => 'maria@example.com']);
    $newsletter = Newsletter::create(['subject' => 'X', 'from_email' => 'f@example.com', 'target_list_id' => $list->id, 'body_markdown' => 'hi', 'status' => 'sent']);
    $this->delivery = NewsletterDelivery::create([
        'newsletter_id' => $newsletter->id, 'contact_id' => $contact->id, 'email_at_send' => $contact->email,
        'status' => 'sent', 'tracking_token' => 'tokABC123',
    ]);
    $this->messageId = "n-{$newsletter->id}-tokABC123@example.com";

    $this->send = fn (string $provider, string $body, array $server = []) => $this->call(
        'POST', "/escalated/webhooks/newsletter/{$provider}", [], [], [],
        $server + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body,
    );
});

/** @return array{0: OpenSSLAsymmetricKey, 1: string} the private key, and the public key as SendGrid shows it */
function sendgridKeyPair(): array
{
    $conf = tempnam(sys_get_temp_dir(), 'ec');
    file_put_contents($conf, "[req]\ndistinguished_name = req\n");
    $key = openssl_pkey_new(['config' => $conf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    unlink($conf);
    $public = openssl_pkey_get_details($key)['key'];

    return [$key, preg_replace('/-----[^-]+-----|\s+/', '', $public)];
}

it('refuses every provider while no key is configured', function (string $provider) {
    $body = json_encode(['RecordType' => 'SpamComplaint', 'MessageID' => $this->messageId]);

    ($this->send)($provider, $body)->assertForbidden();

    expect($this->delivery->fresh()->status)->toBe('sent');
})->with(['postmark', 'mailgun', 'ses', 'sendgrid']);

it('takes Postmark events only with the configured token', function () {
    config(['escalated.inbound_email.postmark.token' => 'postmark-secret']);
    $body = json_encode(['RecordType' => 'SpamComplaint', 'MessageID' => $this->messageId]);

    ($this->send)('postmark', $body, ['HTTP_X_POSTMARK_TOKEN' => 'other'])->assertForbidden();
    expect($this->delivery->fresh()->status)->toBe('sent');

    ($this->send)('postmark', $body, ['HTTP_X_POSTMARK_TOKEN' => 'postmark-secret'])->assertOk();
    expect($this->delivery->fresh()->status)->toBe('complained');
});

it('takes Mailgun events only with a valid signature', function () {
    config(['escalated.inbound_email.mailgun.signing_key' => 'mailgun-secret']);
    $body = fn (string $key) => json_encode([
        'signature' => ['timestamp' => (string) time(), 'token' => 'abc', 'signature' => hash_hmac('sha256', time().'abc', $key)],
        'event-data' => ['event' => 'complained', 'message' => ['headers' => ['message-id' => $this->messageId]]],
    ]);

    ($this->send)('mailgun', $body('other'))->assertForbidden();
    ($this->send)('mailgun', json_encode(['signature' => ['timestamp' => ['x'], 'token' => 'a', 'signature' => 'b']]))->assertForbidden();
    ($this->send)('mailgun', json_encode(['signature' => 'x']))->assertForbidden();
    expect($this->delivery->fresh()->status)->toBe('sent');

    $this->freezeTime();
    ($this->send)('mailgun', $body('mailgun-secret'))->assertOk();
    expect($this->delivery->fresh()->status)->toBe('complained');
});

it('takes SendGrid events only with a valid signature over the body', function () {
    [$private, $public] = sendgridKeyPair();
    config(['escalated.newsletters.webhooks.sendgrid_public_key' => $public]);
    $body = json_encode([['event' => 'spamreport', 'smtp-id' => "<{$this->messageId}>"]]);
    openssl_sign('1700000000'.$body, $signature, $private, OPENSSL_ALGO_SHA256);
    $headers = [
        'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($signature),
        'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => '1700000000',
    ];

    ($this->send)('sendgrid', $body)->assertForbidden();
    ($this->send)('sendgrid', $body.' ', $headers)->assertForbidden();
    expect($this->delivery->fresh()->status)->toBe('sent');

    ($this->send)('sendgrid', $body, $headers)->assertOk();
    expect($this->delivery->fresh()->status)->toBe('complained');
});

it('records a SendGrid bounce as permanent unless the mail was only blocked', function (string $type, string $status) {
    [$private, $public] = sendgridKeyPair();
    config(['escalated.newsletters.webhooks.sendgrid_public_key' => $public]);
    $body = json_encode([['event' => 'bounce', 'type' => $type, 'reason' => 'r', 'smtp-id' => "<{$this->messageId}>"]]);
    openssl_sign('1700000000'.$body, $signature, $private, OPENSSL_ALGO_SHA256);

    ($this->send)('sendgrid', $body, [
        'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($signature),
        'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => '1700000000',
    ])->assertOk();

    expect($this->delivery->fresh()->status)->toBe($status);
})->with([['bounce', 'bounced'], ['blocked', 'sent']]);

it('finds the mail of a Postmark event by its metadata', function () {
    config(['escalated.inbound_email.postmark.token' => 'postmark-secret']);
    $event = fn (mixed $token) => json_encode(['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'MessageID' => '883953f4-6105-42a2-a16a-77a8eac79483', 'Metadata' => ['newsletter_token' => $token]]);

    ($this->send)('postmark', $event(['tokABC123']), ['HTTP_X_POSTMARK_TOKEN' => 'postmark-secret'])->assertOk();
    expect($this->delivery->fresh()->status)->toBe('sent');
    ($this->send)('postmark', $event('tokABC123'), ['HTTP_X_POSTMARK_TOKEN' => 'postmark-secret'])->assertOk();
    expect($this->delivery->fresh()->status)->toBe('bounced');
});

it('takes SES events and confirms the subscription only for the configured topic', function () {
    config(['escalated.newsletters.webhooks.ses_topic_arn' => NEWSLETTER_TOPIC]);
    [$private, $certificate] = SamlIdp::keyPair();
    Http::fake([NEWSLETTER_CERT_URL => Http::response($certificate), '*' => Http::response('ok')]);
    $signed = function (array $payload) use ($private) {
        $payload += ['MessageId' => 'm1', 'TopicArn' => NEWSLETTER_TOPIC, 'Timestamp' => '2026-12-11T12:00:00.000Z', 'SignatureVersion' => '2', 'SigningCertURL' => NEWSLETTER_CERT_URL];
        $string = '';
        foreach (['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'] as $key) {
            $string .= isset($payload[$key]) ? "{$key}\n{$payload[$key]}\n" : '';
        }
        openssl_sign($string, $signature, $private, OPENSSL_ALGO_SHA256);

        return json_encode($payload + ['Signature' => base64_encode($signature)]);
    };
    $complaint = ['Type' => 'Notification', 'Message' => json_encode(['eventType' => 'Complaint', 'mail' => [
        'messageId' => '0100017a-ses-own-id', 'headers' => [['name' => 'Subject', 'value' => 'X'], ['name' => 'Message-ID', 'value' => "<{$this->messageId}>"]],
    ]])];
    // SNS sends its JSON as text/plain.
    $plain = ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'];

    ($this->send)('ses', $signed(['TopicArn' => NEWSLETTER_TOPIC.'-other'] + $complaint), $plain)->assertForbidden();
    ($this->send)('ses', json_encode($complaint + ['TopicArn' => NEWSLETTER_TOPIC]), $plain)->assertForbidden();
    expect($this->delivery->fresh()->status)->toBe('sent');

    ($this->send)('ses', $signed($complaint), $plain)->assertOk();
    expect($this->delivery->fresh()->status)->toBe('complained');

    $url = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=t';
    ($this->send)('ses', $signed(['Type' => 'SubscriptionConfirmation', 'Message' => 'm', 'Token' => 't', 'SubscribeURL' => $url]), $plain)->assertOk();
    Http::assertSent(fn ($request) => $request->url() === $url);
});

it('refuses a Postmark token that is not text', function () {
    config(['escalated.inbound_email.postmark.token' => 'postmark-secret']);

    $this->postJson('/escalated/webhooks/newsletter/postmark?token[]=postmark-secret', [])->assertForbidden();
    $this->postJson('/escalated/webhooks/newsletter/postmark?token=postmark-secret', [])->assertOk();
});

it('asks SNS to try again when confirming the subscription failed', function (Closure $answer) {
    config(['escalated.newsletters.webhooks.ses_topic_arn' => NEWSLETTER_TOPIC]);
    [$private, $certificate] = SamlIdp::keyPair();
    Http::fake([NEWSLETTER_CERT_URL => Http::response($certificate), 'https://sns.us-east-1.amazonaws.com/?Action*' => $answer]);
    $payload = [
        'Message' => 'm', 'MessageId' => 'm1', 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=t',
        'Timestamp' => '2026-12-11T12:00:00.000Z', 'Token' => 't', 'TopicArn' => NEWSLETTER_TOPIC, 'Type' => 'SubscriptionConfirmation',
    ];
    $string = implode('', array_map(fn ($key, $value) => "{$key}\n{$value}\n", array_keys($payload), $payload));
    openssl_sign($string, $signature, $private, OPENSSL_ALGO_SHA256);

    ($this->send)('ses', json_encode($payload + ['SignatureVersion' => '2', 'SigningCertURL' => NEWSLETTER_CERT_URL, 'Signature' => base64_encode($signature)]))
        ->assertStatus(503);
})->with([
    'an error answer' => [fn () => fn () => Http::response('no', 500)],
    'no connection' => [fn () => fn () => throw new ConnectionException('timeout')],
]);

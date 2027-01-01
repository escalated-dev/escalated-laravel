<?php

use Escalated\Laravel\Mail\NewsletterMail;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Services\Newsletter\NewsletterDispatcherService;
use Illuminate\Support\Facades\Mail;

it('sends a newsletter through a real mailer with the ID the bounce webhooks look for', function () {
    config(['escalated.enable_newsletters' => true, 'mail.default' => 'array', 'app.url' => 'https://support.example.com']);
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $contact = Contact::create(['email' => 'maria@example.com']);
    $newsletter = Newsletter::create(['subject' => 'News', 'from_email' => 'f@example.com', 'target_list_id' => $list->id, 'body_markdown' => 'hello', 'status' => 'sending']);
    $delivery = NewsletterDelivery::create([
        'newsletter_id' => $newsletter->id, 'contact_id' => $contact->id, 'email_at_send' => $contact->email,
        'status' => 'pending', 'tracking_token' => 'tokABC123',
    ]);

    app(NewsletterDispatcherService::class)->dispatchBatch();

    expect($delivery->fresh())->failure_reason->toBeNull()->status->toBe('sent');
    $headers = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getHeaders();
    expect($headers->get('Message-ID')->getBodyAsString())->toBe("<n-{$newsletter->id}-tokABC123@support.example.com>")
        ->and($headers->get('X-Metadata-newsletter_token')->getBodyAsString())->toBe('tokABC123')
        ->and($headers->get('List-Unsubscribe')->getBodyAsString())->toContain('/escalated/n/u/tokABC123')
        ->and($headers->get('List-Unsubscribe-Post')->getBodyAsString())->toBe('List-Unsubscribe=One-Click');
});

it('adds the metadata header Postmark reads when mail goes out over SMTP', function (string $transport, array $expected) {
    config(['mail.default' => 'outgoing', 'mail.mailers.outgoing' => ['transport' => $transport]]);
    $mail = new NewsletterMail(new NewsletterDelivery(['newsletter_id' => 1, 'tracking_token' => 'tokABC123']));

    expect(array_intersect_key($mail->headers()->text, ['X-PM-Metadata-newsletter_token' => true]))->toBe($expected);
})->with([
    ['smtp', ['X-PM-Metadata-newsletter_token' => 'tokABC123']],
    ['postmark', []],
]);

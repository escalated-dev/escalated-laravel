<?php

namespace Escalated\Laravel\Http\Controllers\Webhooks;

use Escalated\Laravel\Mail\Adapters\MailgunAdapter;
use Escalated\Laravel\Mail\Adapters\PostmarkAdapter;
use Escalated\Laravel\Mail\Adapters\SesAdapter;
use Escalated\Laravel\Mail\NewsletterMail;
use Escalated\Laravel\Services\Newsletter\NewsletterTrackerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class NewsletterEspWebhookController extends Controller
{
    public function __construct(private readonly NewsletterTrackerService $tracker) {}

    public function postmark(Request $request): mixed
    {
        if (! (new PostmarkAdapter)->verifyRequest($request)) {
            return $this->refuse($request, 'postmark');
        }

        $type = (string) $request->input('RecordType');
        // MessageID is Postmark's own ID, not the one the mail was sent with.
        $metadata = $request->input('Metadata.'.NewsletterMail::TOKEN_METADATA);
        $token = $this->tokenFromMessageId((string) $request->input('MessageID')) ?: (is_string($metadata) ? $metadata : '');
        match ($type) {
            'Open' => $this->tracker->recordOpen($token),
            'Click' => $this->tracker->recordClick($token, (string) $request->input('OriginalLink', '')),
            'Bounce' => $this->tracker->recordBounce(
                $token,
                $this->isHardBounce($request->input('Type')) ? 'hard' : 'soft',
                (string) $request->input('Description', ''),
            ),
            'SpamComplaint' => $this->tracker->recordComplaint($token),
            default => null,
        };

        return response()->json(['ok' => true]);
    }

    public function mailgun(Request $request): mixed
    {
        // Event webhooks sign the same way as inbound mail, one level deeper.
        $signature = array_filter((array) $request->input('signature'), 'is_scalar');
        if (! (new MailgunAdapter)->verifyRequest(Request::create('/', 'POST', array_map('strval', $signature)))) {
            return $this->refuse($request, 'mailgun');
        }

        $event = (string) $request->input('event-data.event');
        $messageId = (string) $request->input('event-data.message.headers.message-id');
        $token = $this->tokenFromMessageId($messageId);
        match ($event) {
            'opened' => $this->tracker->recordOpen($token),
            'clicked' => $this->tracker->recordClick($token, (string) $request->input('event-data.url', '')),
            'failed' => $request->input('event-data.severity') === 'permanent'
                ? $this->tracker->recordBounce($token, 'hard', (string) $request->input('event-data.delivery-status.description', ''))
                : $this->tracker->recordBounce($token, 'soft', (string) $request->input('event-data.delivery-status.description', '')),
            'complained' => $this->tracker->recordComplaint($token),
            default => null,
        };

        return response()->json(['ok' => true]);
    }

    public function ses(Request $request): mixed
    {
        $adapter = new SesAdapter;
        if (! $adapter->verifyRequest($request, config('escalated.newsletters.webhooks.ses_topic_arn') ?: null)) {
            return $this->refuse($request, 'ses');
        }

        // SNS sends JSON as text/plain, so the body is read as JSON here.
        $payload = $request->json()->all();
        if (($payload['Type'] ?? null) === 'SubscriptionConfirmation') {
            $confirmed = $adapter->confirmSubscription($payload);

            // SNS delivers the confirmation again after a server error.
            return response()->json(['ok' => $confirmed], $confirmed ? 200 : 503);
        }

        $body = $payload['Message'] ?? null;
        if (is_string($body)) {
            $body = json_decode($body, true);
        }
        $eventType = $body['eventType'] ?? null;
        $token = $this->sesToken(is_array($body['mail'] ?? null) ? $body['mail'] : []);
        match ($eventType) {
            'Open' => $this->tracker->recordOpen($token),
            'Click' => $this->tracker->recordClick($token, $body['click']['link'] ?? ''),
            'Bounce' => ($body['bounce']['bounceType'] ?? '') === 'Permanent'
                ? $this->tracker->recordBounce($token, 'hard', $body['bounce']['bounceSubType'] ?? null)
                : $this->tracker->recordBounce($token, 'soft', $body['bounce']['bounceSubType'] ?? null),
            'Complaint' => $this->tracker->recordComplaint($token),
            default => null,
        };

        return response()->json(['ok' => true]);
    }

    public function sendgrid(Request $request): mixed
    {
        if (! $this->signedBySendgrid($request)) {
            return $this->refuse($request, 'sendgrid');
        }

        foreach ((array) $request->json()->all() as $event) {
            $messageId = $event['smtp-id'] ?? $event['sg_message_id'] ?? '';
            $token = $this->tokenFromMessageId($messageId);
            match ($event['event'] ?? null) {
                'open' => $this->tracker->recordOpen($token),
                'click' => $this->tracker->recordClick($token, $event['url'] ?? ''),
                'bounce' => $this->tracker->recordBounce(
                    $token,
                    // "blocked" is a refusal for now; every other bounce is permanent.
                    ($event['type'] ?? '') === 'blocked' ? 'soft' : 'hard',
                    $event['reason'] ?? null,
                ),
                'dropped' => $this->tracker->recordBounce($token, 'hard', $event['reason'] ?? null),
                'spamreport' => $this->tracker->recordComplaint($token),
                default => null,
            };
        }

        return response()->json(['ok' => true]);
    }

    private function refuse(Request $request, string $provider): JsonResponse
    {
        Log::warning('Escalated: Newsletter webhook verification failed.', ['provider' => $provider, 'ip' => $request->ip()]);

        return response()->json(['error' => __('escalated::messages.inbound_email.invalid_signature')], 403);
    }

    /** SendGrid signs the timestamp header plus the raw body with an ECDSA key. */
    private function signedBySendgrid(Request $request): bool
    {
        $key = preg_replace('/-----[^-]+-----|\s+/', '', (string) config('escalated.newsletters.webhooks.sendgrid_public_key'));
        $signature = base64_decode((string) $request->header('X-Twilio-Email-Event-Webhook-Signature'), true);
        $timestamp = (string) $request->header('X-Twilio-Email-Event-Webhook-Timestamp');
        if ($key === '' || ! $signature || $timestamp === '') {
            return false;
        }

        $publicKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n").'-----END PUBLIC KEY-----');

        return $publicKey !== false
            && openssl_verify($timestamp.$request->getContent(), $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private function isHardBounce(?string $postmarkType): bool
    {
        return in_array($postmarkType, ['HardBounce', 'BadEmailAddress', 'BlockedRecipient'], true);
    }

    /** `messageId` is the ID SES gave the mail. The headers keep the one it was sent with. */
    private function sesToken(array $mail): string
    {
        $ids = [$mail['commonHeaders']['messageId'] ?? null, $mail['messageId'] ?? null];
        foreach ((array) ($mail['headers'] ?? []) as $header) {
            if (is_array($header) && is_string($header['name'] ?? null) && strcasecmp($header['name'], 'Message-ID') === 0) {
                $ids[] = $header['value'] ?? null;
            }
        }

        foreach ($ids as $id) {
            if (is_string($id) && ($token = $this->tokenFromMessageId($id)) !== '') {
                return $token;
            }
        }

        return '';
    }

    private function tokenFromMessageId(string $messageId): string
    {
        if (preg_match('/n-\d+-([A-Za-z0-9]+)@/', $messageId, $m)) {
            return $m[1];
        }
        if (preg_match('/^n-\d+-([A-Za-z0-9]+)$/', explode('@', $messageId)[0] ?? '', $m)) {
            return $m[1];
        }

        return '';
    }
}

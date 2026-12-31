<?php

namespace Escalated\Laravel\Mail\Adapters;

use Escalated\Laravel\Mail\AddressParser;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\S3ObjectFetcher;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SesAdapter implements InboundAdapter
{
    /**
     * Parse an AWS SES/SNS inbound notification into an InboundMessage.
     *
     * SES forwards emails via SNS notifications. The SNS payload contains:
     * - Type: "Notification"
     * - Message: JSON string with SES mail/receipt data
     *   - mail.source, mail.destination, mail.headers, mail.commonHeaders
     *   - receipt: processing results
     *   - content: raw MIME message, from an SNS receipt-rule action
     *     (base64 when the action's encoding is Base64)
     *   - no content, and receipt.action.type "S3", from an S3 action
     *     with an SNS topic: the message is in the bucket, fetched when
     *     escalated.inbound_email.ses.s3_bucket names that bucket
     *
     * For SNS subscription confirmation, Type will be "SubscriptionConfirmation"
     * and we must visit the SubscribeURL to confirm.
     */
    public function parseRequest(Request $request): InboundMessage
    {
        $payload = $request->json()->all();

        // Handle SNS subscription confirmation
        if (($payload['Type'] ?? '') === 'SubscriptionConfirmation') {
            $this->confirmSubscription($payload);

            // Return a minimal message that the service will see as processed
            return new InboundMessage(
                fromEmail: 'sns-confirmation@amazonaws.com',
                fromName: 'AWS SNS',
                toEmail: (string) EscalatedSettings::get('inbound_email_address', config('escalated.inbound_email.address', '')),
                subject: '[SNS Subscription Confirmation]',
                bodyText: 'SNS subscription confirmed.',
                bodyHtml: null,
            );
        }

        $message = json_decode($payload['Message'] ?? '{}', true);
        $mail = $message['mail'] ?? [];
        $commonHeaders = $mail['commonHeaders'] ?? [];
        $headers = $this->parseHeaders($mail['headers'] ?? []);

        $sender = $this->sender($mail);

        $toAddresses = $commonHeaders['to'] ?? ($mail['destination'] ?? []);
        $toRaw = is_array($toAddresses) ? ($toAddresses[0] ?? '') : $toAddresses;

        $subject = $commonHeaders['subject'] ?? ($headers['Subject'] ?? '');

        // Extract body from raw content if available
        $bodyText = null;
        $bodyHtml = null;
        $attachments = [];

        $content = $this->rawMessage($message);
        if ($content) {
            $parsed = $this->parseRawMime($content);
            $bodyText = $parsed['bodyText'];
            $bodyHtml = $parsed['bodyHtml'];
            $attachments = $parsed['attachments'];
        }

        return new InboundMessage(
            fromEmail: $sender['email'],
            fromName: $sender['name'] ?: null,
            toEmail: AddressParser::firstEmail((string) $toRaw),
            subject: $subject,
            bodyText: $bodyText,
            bodyHtml: $bodyHtml,
            messageId: $commonHeaders['messageId'] ?? ($headers['Message-ID'] ?? null),
            inReplyTo: $headers['In-Reply-To'] ?? null,
            references: $headers['References'] ?? null,
            headers: $headers,
            attachments: $attachments,
            authentication: $this->authentication($message),
        );
    }

    /**
     * The one mailbox in the From header. SES also passes the header as it
     * was received, which is what its DMARC verdict covers: when that is
     * present it must be a single header naming the same address, or the
     * message has no identified sender.
     *
     * @return array{email: string, name: string}
     */
    protected function sender(array $mail): array
    {
        $received = [];
        foreach ((array) ($mail['headers'] ?? []) as $header) {
            if (is_array($header) && strcasecmp(trim((string) ($header['name'] ?? '')), 'From') === 0) {
                $received[] = (string) ($header['value'] ?? '');
            }
        }

        // Never the envelope address (mail.source): it need not be the author's.
        $listed = $mail['commonHeaders']['from'] ?? $received[0] ?? '';
        $listed = implode(', ', array_filter((array) $listed, 'is_string'));
        $sender = AddressParser::sender($listed);

        if ($received === [] || (count($received) === 1 && strcasecmp(AddressParser::sender($received[0])['email'], $sender['email']) === 0)) {
            return $sender;
        }

        return ['email' => '', 'name' => mb_substr($listed, 0, 255)];
    }

    /**
     * The raw MIME message: inline from an SNS action, or read from S3 for
     * an S3 action. SNS carries at most about 150 KB inline, so larger
     * mail (attachments) needs the S3 action.
     */
    protected function rawMessage(array $message): ?string
    {
        $action = is_array($message['receipt']['action'] ?? null) ? $message['receipt']['action'] : [];
        $content = $message['content'] ?? null;

        if (is_string($content) && $content !== '') {
            if (strtoupper((string) ($action['encoding'] ?? '')) === 'BASE64') {
                $decoded = base64_decode($content, true);

                return $decoded !== false ? $decoded : $content;
            }

            return $content;
        }

        if (strtoupper((string) ($action['type'] ?? '')) !== 'S3') {
            return null;
        }

        return $this->fetchFromS3($action);
    }

    /**
     * Read a message an S3 action stored. Only from the bucket named in
     * escalated.inbound_email.ses.s3_bucket; with none set the message is
     * handled as before (no body), and a warning is logged. A failed read
     * throws, so the webhook answers 500 and SNS delivers the
     * notification again later.
     */
    protected function fetchFromS3(array $action): ?string
    {
        $bucket = (string) config('escalated.inbound_email.ses.s3_bucket', '');
        $notifiedBucket = (string) ($action['bucketName'] ?? '');
        $key = $action['objectKey'] ?? null;

        if ($bucket === '') {
            Log::warning('Escalated: SES stored this message in S3, but escalated.inbound_email.ses.s3_bucket is not set; it is processed without its body.', [
                'bucket' => $notifiedBucket,
            ]);

            return null;
        }

        if ($notifiedBucket !== $bucket) {
            Log::warning('Escalated: SES notification names a bucket other than escalated.inbound_email.ses.s3_bucket; not fetched.', [
                'bucket' => $notifiedBucket,
            ]);

            return null;
        }

        // HTTP clients can normalize standalone dot segments to a different object.
        if (! is_string($key) || $key === '' || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $key)) {
            throw new \RuntimeException('Missing or invalid SES S3 object key.');
        }

        $fetcher = $this->s3Fetcher();
        if ($fetcher === null) {
            throw new \RuntimeException('escalated.inbound_email.ses.s3_bucket is set but no S3 credentials are configured (ESCALATED_SES_S3_KEY / ESCALATED_SES_S3_SECRET, or AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY).');
        }

        return $fetcher->get($bucket, $key);
    }

    protected function s3Fetcher(): ?S3ObjectFetcher
    {
        return S3ObjectFetcher::fromConfig();
    }

    /**
     * Sender authentication from the SES receipt verdicts
     * (receipt.spfVerdict / dkimVerdict / dmarcVerdict). The SNS
     * notification is signed by AWS, so these are trusted; any
     * Authentication-Results header inside the message is not read.
     */
    protected function authentication(array $message): ?array
    {
        $receipt = is_array($message['receipt'] ?? null) ? $message['receipt'] : [];
        $mail = is_array($message['mail'] ?? null) ? $message['mail'] : [];

        $dkimSignatures = [];
        foreach ((array) ($mail['headers'] ?? []) as $header) {
            if (is_array($header) && strcasecmp((string) ($header['name'] ?? ''), 'DKIM-Signature') === 0) {
                $dkimSignatures[] = (string) ($header['value'] ?? '');
            }
        }

        return SenderAuthentication::fromSesReceipt($receipt, isset($mail['source']) ? (string) $mail['source'] : null, $dkimSignatures)
            ?? ['source' => SenderAuthentication::SOURCE_SES];
    }

    /**
     * Verify the AWS SNS message signature.
     *
     * Validates:
     * 1. The TopicArn matches the configured ARN
     * 2. The message signature is valid using the SNS signing certificate
     *
     * @param  string|null  $topicArn  The topic to accept; the inbound email topic when null.
     */
    public function verifyRequest(Request $request, ?string $topicArn = null): bool
    {
        $payload = $request->json()->all();

        // Verify the TopicArn matches configuration (required — reject if not configured)
        $configuredArn = $topicArn ?? EscalatedSettings::get('ses_topic_arn', config('escalated.inbound_email.ses.topic_arn'));
        if (empty($configuredArn)) {
            Log::warning('Escalated: SES Topic ARN not configured — rejecting request.');

            return false;
        }

        if (($payload['TopicArn'] ?? '') !== $configuredArn) {
            return false;
        }

        // Verify the SNS message signature
        return $this->verifySnsSignature($payload);
    }

    /**
     * Confirm an SNS subscription by visiting the SubscribeURL.
     * Validates the URL is a legitimate Amazon SNS endpoint before fetching (SSRF prevention).
     *
     * @return bool Whether SNS accepted the confirmation.
     */
    public function confirmSubscription(array $payload): bool
    {
        $subscribeUrl = $payload['SubscribeURL'] ?? null;

        if (! $subscribeUrl || ! $this->isValidSnsUrl($subscribeUrl)) {
            Log::warning('Escalated: Rejected SNS SubscribeURL — not a valid Amazon SNS URL.', [
                'url' => $subscribeUrl ?? '(none)',
            ]);

            return false;
        }

        // Verify the subscription confirmation signature before confirming
        if (! $this->verifySnsSignature($payload)) {
            Log::warning('Escalated: Rejected SNS subscription confirmation — invalid signature.');

            return false;
        }

        try {
            $response = $this->snsHttp()->get($subscribeUrl);
            if (! $response->successful()) {
                Log::error('Escalated: Failed to confirm SNS subscription.', ['status' => $response->status()]);

                return false;
            }
            Log::info('Escalated: SNS subscription confirmed.', ['topic' => $payload['TopicArn'] ?? 'unknown']);

            return true;
        } catch (\Throwable $e) {
            Log::error('Escalated: Failed to confirm SNS subscription.', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Verify the SNS message signature using the certificate.
     */
    protected function verifySnsSignature(array $payload): bool
    {
        $certUrl = $payload['SigningCertURL'] ?? '';

        // Validate the certificate URL is from Amazon
        if (! $this->isValidSnsUrl($certUrl)) {
            return false;
        }

        // SignatureVersion 1 is signed with SHA1, 2 (a topic setting) with
        // SHA256. A missing version is the original format, 1.
        $algorithm = match ((string) ($payload['SignatureVersion'] ?? '1')) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        if ($algorithm === null) {
            return false;
        }

        $signature = base64_decode($payload['Signature'] ?? '', true);
        if ($signature === false) {
            return false;
        }

        try {
            $response = $this->snsHttp()->get($certUrl);
            if (! $response->successful()) {
                return false;
            }

            $certificate = openssl_get_publickey($response->body());
            if ($certificate === false) {
                return false;
            }

            $stringToSign = $this->buildSnsSigningString($payload);

            $result = openssl_verify($stringToSign, $signature, $certificate, $algorithm);

            return $result === 1;
        } catch (\Throwable $e) {
            Log::warning('Escalated: SNS signature verification failed.', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The client for the two requests this adapter makes to SNS (the signing
     * certificate and SubscribeURL): both URLs are checked to be on
     * sns.<region>.amazonaws.com, so a redirect elsewhere is not followed,
     * and a slow answer cannot hold the webhook open.
     */
    protected function snsHttp(): PendingRequest
    {
        return Http::timeout(10)->connectTimeout(5)->withoutRedirecting();
    }

    /**
     * Validate that the SigningCertURL is a legitimate Amazon SNS URL.
     */
    protected function isValidSnsUrl(string $url): bool
    {
        $parsed = parse_url($url);

        if (! $parsed || ($parsed['scheme'] ?? '') !== 'https') {
            return false;
        }

        // No user info and no port: the request must go to the SNS host on
        // the standard https port and nowhere else.
        if (isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
            return false;
        }

        $host = $parsed['host'] ?? '';

        return (bool) preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host);
    }

    /**
     * Build the signing string for SNS signature verification.
     */
    protected function buildSnsSigningString(array $payload): string
    {
        // The signed text joins names and values with line breaks. Only a
        // known Type keeps a message of another topic, whose text holds such
        // names, from being cut into the fields of this topic.
        $keys = match ($payload['Type'] ?? null) {
            'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
            'SubscriptionConfirmation', 'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
            default => throw new \UnexpectedValueException('Unknown SNS message type.'),
        };

        $stringToSign = '';
        foreach ($keys as $key) {
            if (isset($payload[$key])) {
                $stringToSign .= "{$key}\n{$payload[$key]}\n";
            }
        }

        return $stringToSign;
    }

    /**
     * Parse a raw MIME message into text/html bodies and attachments.
     */
    protected function parseRawMime(string $rawMime): array
    {
        $result = [
            'bodyText' => null,
            'bodyHtml' => null,
            'attachments' => [],
        ];

        // Simple MIME parsing for common cases
        // For production, consider using a dedicated MIME parser library
        if (preg_match('/Content-Type:\s*multipart\/\w+;\s*boundary="?([^"\s;]+)"?/i', $rawMime, $matches)) {
            $boundary = $matches[1];
            $parts = explode("--{$boundary}", $rawMime);

            foreach ($parts as $part) {
                $part = trim($part);
                if (empty($part) || $part === '--') {
                    continue;
                }

                // Separate headers and body
                $segments = preg_split('/\r?\n\r?\n/', $part, 2);
                if (count($segments) < 2) {
                    continue;
                }

                [$partHeaders, $partBody] = $segments;

                $contentType = '';
                if (preg_match('/Content-Type:\s*([^\s;]+)/i', $partHeaders, $ctMatch)) {
                    $contentType = strtolower($ctMatch[1]);
                }

                $isAttachment = (bool) preg_match('/Content-Disposition:\s*attachment/i', $partHeaders);

                if ($isAttachment) {
                    $filename = 'attachment';
                    if (preg_match('/filename="?([^";\r\n]+)"?/i', $partHeaders, $fnMatch)) {
                        $filename = trim($fnMatch[1]);
                    }

                    $encoding = '';
                    if (preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $partHeaders, $encMatch)) {
                        $encoding = strtolower($encMatch[1]);
                    }

                    $decoded = $this->decodeContent($partBody, $encoding);

                    $result['attachments'][] = [
                        'filename' => $filename,
                        'content' => $decoded,
                        'contentType' => $contentType ?: 'application/octet-stream',
                        'size' => strlen($decoded),
                    ];
                } elseif ($contentType === 'text/plain' && $result['bodyText'] === null) {
                    $encoding = '';
                    if (preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $partHeaders, $encMatch)) {
                        $encoding = strtolower($encMatch[1]);
                    }
                    $result['bodyText'] = $this->decodeContent($partBody, $encoding);
                } elseif ($contentType === 'text/html' && $result['bodyHtml'] === null) {
                    $encoding = '';
                    if (preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $partHeaders, $encMatch)) {
                        $encoding = strtolower($encMatch[1]);
                    }
                    $result['bodyHtml'] = $this->decodeContent($partBody, $encoding);
                }
            }
        } else {
            // Single-part message — treat entire content as text body
            $segments = preg_split('/\r?\n\r?\n/', $rawMime, 2);
            if (count($segments) === 2) {
                $result['bodyText'] = trim($segments[1]);
            } else {
                $result['bodyText'] = trim($rawMime);
            }
        }

        return $result;
    }

    /**
     * Decode content based on the Content-Transfer-Encoding.
     */
    protected function decodeContent(string $content, string $encoding): string
    {
        return match ($encoding) {
            'base64' => base64_decode(trim($content), true) ?: $content,
            'quoted-printable' => quoted_printable_decode($content),
            default => $content,
        };
    }

    /**
     * Parse SES mail headers into key => value pairs.
     */
    protected function parseHeaders(array $headers): array
    {
        $parsed = [];

        foreach ($headers as $header) {
            if (isset($header['name'], $header['value'])) {
                $parsed[$header['name']] = $header['value'];
            }
        }

        return $parsed;
    }
}

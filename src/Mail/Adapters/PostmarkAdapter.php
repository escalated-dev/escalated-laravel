<?php

namespace Escalated\Laravel\Mail\Adapters;

use Escalated\Laravel\Mail\AddressParser;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Http\Request;

class PostmarkAdapter implements InboundAdapter
{
    /**
     * Parse a Postmark inbound webhook JSON payload into an InboundMessage.
     *
     * Postmark sends a JSON POST with fields:
     * - From, FromName, FromFull: {Email, Name}
     * - To, ToFull: [{Email, Name}]
     * - Subject
     * - TextBody, HtmlBody, StrippedTextReply
     * - MessageID, Headers: [{Name, Value}]
     * - Attachments: [{Name, Content (base64), ContentType, ContentLength}]
     */
    public function parseRequest(Request $request): InboundMessage
    {
        $data = $request->json()->all();

        $fromFull = $data['FromFull'] ?? [];
        $fromEmail = $fromFull['Email'] ?? null;
        $fromName = $fromFull['Name'] ?? ($data['FromName'] ?? null);

        // From is the whole header and FromFull one mailbox of it, so when
        // both are given they must name the same one.
        $listed = (string) ($data['From'] ?? $fromEmail);
        $sender = AddressParser::sender($listed);
        if ($fromEmail !== null) {
            $email = AddressParser::sender((string) $fromEmail)['email'];
            $sender = strcasecmp($email, $sender['email']) === 0
                ? ['email' => $email, 'name' => $sender['name']]
                : ['email' => '', 'name' => mb_substr($listed, 0, 255)];
        }

        $toFull = $data['ToFull'] ?? [];
        $toEmail = ! empty($toFull) ? ($toFull[0]['Email'] ?? '') : ($data['To'] ?? '');

        $headers = $this->parseHeaders($data['Headers'] ?? []);
        $inReplyTo = $headers['In-Reply-To'] ?? null;
        $references = $headers['References'] ?? null;

        $attachments = $this->parseAttachments($data['Attachments'] ?? []);

        return new InboundMessage(
            fromEmail: $sender['email'],
            fromName: $sender['email'] !== '' && ! empty($fromName) ? $fromName : ($sender['name'] ?: null),
            toEmail: AddressParser::firstEmail((string) $toEmail),
            subject: $data['Subject'] ?? '',
            bodyText: $data['TextBody'] ?? null,
            bodyHtml: $data['HtmlBody'] ?? null,
            messageId: $data['MessageID'] ?? null,
            inReplyTo: $inReplyTo,
            references: $references,
            headers: $headers,
            attachments: $attachments,
            authentication: $this->authentication($data['Headers'] ?? []),
        );
    }

    /**
     * Sender authentication from the first Authentication-Results header
     * in Postmark's Headers array, which lists the message's headers top
     * first. Only that one is trusted: it is the one the receiving server
     * added, and later ones arrived with the message.
     */
    protected function authentication(mixed $headers): ?array
    {
        $ordered = [];
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (is_array($header) && isset($header['Name'], $header['Value'])) {
                $ordered[] = [(string) $header['Name'], (string) $header['Value']];
            }
        }

        return SenderAuthentication::fromOrderedHeaders($ordered);
    }

    /**
     * Verify the Postmark inbound webhook request.
     *
     * Postmark does not sign inbound webhooks, so verification is done
     * by checking for a configured token in the request URL or payload.
     * The recommended approach is to use a secret URL path segment.
     */
    public function verifyRequest(Request $request): bool
    {
        $configuredToken = EscalatedSettings::get('postmark_inbound_token', config('escalated.inbound_email.postmark.token'));

        // Reject if no token is configured — require explicit configuration
        if (empty($configuredToken)) {
            return false;
        }

        // Check the X-Postmark-Token header (custom header sent by Postmark if configured)
        $requestToken = $request->header('X-Postmark-Token');

        if (! empty($requestToken)) {
            return hash_equals($configuredToken, $requestToken);
        }

        // Fallback: check query parameter
        $queryToken = $request->query('token');

        return is_string($queryToken) && hash_equals($configuredToken, $queryToken);
    }

    /**
     * Parse Postmark headers array into key => value pairs.
     */
    protected function parseHeaders(array $headers): array
    {
        $parsed = [];

        foreach ($headers as $header) {
            if (isset($header['Name'], $header['Value'])) {
                $parsed[$header['Name']] = $header['Value'];
            }
        }

        return $parsed;
    }

    /**
     * Parse Postmark attachments into normalized format.
     */
    protected function parseAttachments(array $attachments): array
    {
        $parsed = [];

        foreach ($attachments as $attachment) {
            $content = base64_decode($attachment['Content'] ?? '', true);

            if ($content !== false) {
                $parsed[] = [
                    'filename' => $attachment['Name'] ?? 'attachment',
                    'content' => $content,
                    'contentType' => $attachment['ContentType'] ?? 'application/octet-stream',
                    'size' => $attachment['ContentLength'] ?? strlen($content),
                ];
            }
        }

        return $parsed;
    }
}

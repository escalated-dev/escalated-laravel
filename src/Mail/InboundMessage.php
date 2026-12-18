<?php

namespace Escalated\Laravel\Mail;

class InboundMessage
{
    /**
     * @param  string  $fromEmail  Sender email address.
     * @param  string|null  $fromName  Sender display name.
     * @param  string  $toEmail  Recipient email address.
     * @param  string  $subject  Email subject line.
     * @param  string|null  $bodyText  Plain-text body.
     * @param  string|null  $bodyHtml  HTML body.
     * @param  string|null  $messageId  The Message-ID header value.
     * @param  string|null  $inReplyTo  The In-Reply-To header value.
     * @param  string|null  $references  The References header value.
     * @param  array  $headers  All raw headers as key => value pairs.
     * @param  array  $attachments  Array of attachment arrays with keys: filename, content, contentType, size.
     * @param  array|null  $authentication  Sender-authentication results from the receiving server, shaped as
     *                                      {@see SenderAuthentication} describes (spf, dkim, dmarc, ...), or
     *                                      null when the adapter has none.
     */
    public function __construct(
        public string $fromEmail,
        public ?string $fromName,
        public string $toEmail,
        public string $subject,
        public ?string $bodyText,
        public ?string $bodyHtml,
        public ?string $messageId = null,
        public ?string $inReplyTo = null,
        public ?string $references = null,
        public array $headers = [],
        public array $attachments = [],
        public ?array $authentication = null,
    ) {}

    /**
     * Every address this message was delivered to, as far as we can tell:
     * the adapter's recipient, then the To, Delivered-To and X-Original-To
     * headers, in that order, without duplicates (compared ignoring case;
     * the first spelling is kept, since a user id in the address may be
     * case-sensitive).
     *
     * @return list<string>
     */
    public function recipientAddresses(): array
    {
        $values = [$this->toEmail];
        foreach ($this->headers as $name => $value) {
            if (in_array(strtolower((string) $name), ['to', 'delivered-to', 'x-original-to'], true)) {
                $values = [...$values, ...(is_array($value) ? $value : [$value])];
            }
        }

        $addresses = [];
        foreach ($values as $value) {
            if (preg_match_all('/[^\s<>,;:"\'()]+@[^\s<>,;:"\'()]+/', (string) $value, $matches)) {
                foreach ($matches[0] as $address) {
                    $addresses[strtolower($address)] ??= $address;
                }
            }
        }

        return array_values($addresses);
    }

    /** The domain of the From address, lower-cased. */
    public function fromDomain(): string
    {
        $at = strrpos($this->fromEmail, '@');

        return $at === false ? '' : strtolower(trim(substr($this->fromEmail, $at + 1)));
    }

    /**
     * Get the best available body content, preferring plain text.
     */
    public function getBody(): string
    {
        if (! empty($this->bodyText)) {
            return $this->bodyText;
        }

        if (! empty($this->bodyHtml)) {
            return strip_tags($this->bodyHtml);
        }

        return '';
    }

    /**
     * Get all raw headers as a single string for storage.
     */
    public function getRawHeadersString(): ?string
    {
        if (empty($this->headers)) {
            return null;
        }

        $lines = [];
        foreach ($this->headers as $key => $value) {
            $lines[] = "{$key}: {$value}";
        }

        return implode("\r\n", $lines);
    }
}

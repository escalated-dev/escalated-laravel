<?php

namespace Escalated\Laravel\Mail\Adapters;

use Escalated\Laravel\Exceptions\MailboxBusyException;
use Escalated\Laravel\Exceptions\MailboxLostException;
use Escalated\Laravel\Mail\InboundMessage;
use Escalated\Laravel\Mail\MailboxLock;
use Escalated\Laravel\Mail\SenderAuthentication;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ImapAdapter implements InboundAdapter
{
    /**
     * IMAP adapter does not parse HTTP requests — it fetches emails directly.
     * This method is not used for IMAP. See fetchMessages() instead.
     *
     * @throws \RuntimeException Always, since IMAP does not use HTTP webhooks.
     */
    public function parseRequest(Request $request): InboundMessage
    {
        throw new \RuntimeException('ImapAdapter does not support HTTP request parsing. Use fetchMessages() instead.');
    }

    /**
     * IMAP adapter does not receive HTTP webhooks, so verification is not applicable.
     */
    public function verifyRequest(Request $request): bool
    {
        return false;
    }

    /** Whether the PHP extension this adapter needs is loaded. */
    public function available(): bool
    {
        return function_exists('imap_open');
    }

    /**
     * Connect to the IMAP server and fetch unread messages, marking each one
     * read. Use poll() to mark a message read only once it was handled.
     * Returns none while another run is polling the mailbox.
     *
     * @return InboundMessage[]
     */
    public function fetchMessages(): array
    {
        $messages = [];
        try {
            $this->poll(function (?InboundMessage $message, ?\Throwable $error, ?string $mailboxId) use (&$messages) {
                if ($message === null) {
                    Log::error('Escalated: Failed to parse IMAP message.', ['message' => $mailboxId, 'error' => $error?->getMessage()]);

                    return false;
                }
                $messages[] = $message;

                return true;
            });
        } catch (MailboxBusyException) {
            Log::info('Escalated: The IMAP mailbox is still being polled by another run.');
        } catch (MailboxLostException $e) {
            // Those taken so far are marked read, so they must be returned.
            Log::warning('Escalated: The IMAP poll lost its hold on the mailbox and stopped early.', ['error' => $e->getPrevious()?->getMessage()]);
        }

        return $messages;
    }

    /**
     * Hand unread messages to $handle one at a time, oldest first. A message
     * is downloaded only when its turn comes, and marked read only when
     * $handle returns true. One that cannot be read is passed as null with
     * the error. The third argument names the message in the mailbox.
     *
     * One run at a time polls a mailbox. A run that stalls so long that it
     * loses the mailbox stops before its next message.
     *
     * @param  callable(?InboundMessage, ?\Throwable, ?string): bool  $handle
     * @param  int|null  $limit  Most messages to hand over; null for all.
     * @return int How many messages were unread.
     *
     * @throws MailboxBusyException When another run is polling the mailbox.
     * @throws MailboxLostException When the run stopped early because it lost the mailbox.
     */
    public function poll(callable $handle, ?int $limit = null): int
    {
        ['host' => $host, 'port' => $port, 'username' => $username, 'mailbox' => $mailbox] = $this->settings();
        $lock = new MailboxLock([strtolower($host), (string) $port, $username, $mailbox]);
        if (! $lock->acquire()) {
            throw new MailboxBusyException('The IMAP mailbox is still being polled by another run.');
        }

        try {
            return $this->pollLocked($lock, $handle, $limit);
        } finally {
            rescue(fn () => $lock->release());
        }
    }

    private function pollLocked(MailboxLock $lock, callable $handle, ?int $limit): int
    {
        $connection = $this->connect();

        try {
            $unread = $this->unreadMessages($connection);
            $validity = $unread === [] ? null : $this->uidValidity($connection);

            foreach (array_slice($unread, 0, $limit) as $uid) {
                $this->keepHold($lock);

                // Together these name the message for as long as it stays in the mailbox.
                $mailboxId = "IMAP UID {$uid}".($validity !== null ? ", UIDVALIDITY {$validity}" : '');
                $message = $error = null;
                try {
                    $message = $this->parseImapMessage($connection, $uid)
                        ?? throw new \RuntimeException('The message has no readable header.');
                } catch (\Throwable $e) {
                    $error = $e;
                }

                // The download may have been slow, so check again.
                $this->keepHold($lock);

                if ($handle($message, $error, $mailboxId)) {
                    $this->markSeen($connection, $uid);
                }
            }

            return count($unread);
        } finally {
            $this->disconnect($connection);
        }
    }

    /** Extend the hold on the mailbox, or stop the poll. */
    private function keepHold(MailboxLock $lock): void
    {
        $cause = null;
        try {
            if ($lock->renew()) {
                return;
            }
        } catch (\Throwable $e) {
            $cause = $e;
        }

        throw new MailboxLostException('The poll lost its hold on the mailbox and stopped early.', 0, $cause);
    }

    /** @return array{host: string, port: int, encryption: string, username: string, password: string, mailbox: string} */
    private function settings(): array
    {
        $config = config('escalated.inbound_email.imap');

        return [
            'host' => (string) EscalatedSettings::get('imap_host', $config['host'] ?? ''),
            'port' => EscalatedSettings::getInt('imap_port', (int) ($config['port'] ?? 993)),
            'encryption' => (string) EscalatedSettings::get('imap_encryption', $config['encryption'] ?? 'ssl'),
            'username' => (string) EscalatedSettings::get('imap_username', $config['username'] ?? ''),
            'password' => (string) EscalatedSettings::get('imap_password', $config['password'] ?? ''),
            'mailbox' => (string) EscalatedSettings::get('imap_mailbox', $config['mailbox'] ?? 'INBOX'),
        ];
    }

    protected function connect(): mixed
    {
        ['host' => $host, 'port' => $port, 'encryption' => $encryption, 'username' => $username, 'password' => $password, 'mailbox' => $mailbox] = $this->settings();

        if (empty($host) || empty($username) || empty($password)) {
            throw new \RuntimeException('IMAP configuration is incomplete. Check host, username, and password.');
        }

        $connection = @imap_open($this->buildConnectionString($host, $port, $encryption, $mailbox), $username, $password);

        if ($connection === false) {
            $error = imap_last_error() ?: 'Unknown error';
            throw new \RuntimeException("Failed to connect to IMAP server: {$error}");
        }

        return $connection;
    }

    protected function disconnect(mixed $connection): void
    {
        imap_close($connection);
    }

    /**
     * UIDs, oldest first. Unlike message numbers they stay the same when
     * another client removes a message during the poll.
     *
     * @return list<int>
     */
    protected function unreadMessages(mixed $connection): array
    {
        return imap_search($connection, 'UNSEEN', SE_UID) ?: [];
    }

    protected function markSeen(mixed $connection, int $uid): void
    {
        imap_setflag_full($connection, (string) $uid, '\\Seen', ST_UID);
    }

    /** The mailbox's UIDVALIDITY, or null when the server does not give it. */
    protected function uidValidity(mixed $connection): ?int
    {
        $status = rescue(function () use ($connection) {
            $open = imap_check($connection);

            return $open ? imap_status($connection, $open->Mailbox, SA_UIDVALIDITY) : false;
        }, false, report: false);

        return $status ? $status->uidvalidity : null;
    }

    /**
     * Build the IMAP connection string.
     */
    protected function buildConnectionString(string $host, int $port, string $encryption, string $mailbox): string
    {
        $flags = match ($encryption) {
            'ssl' => '/imap/ssl',
            'tls' => '/imap/tls',
            'notls' => '/imap/notls',
            default => '/imap/ssl',
        };

        // Add /novalidate-cert for self-signed certificates in non-production
        if (! app()->isProduction()) {
            $flags .= '/novalidate-cert';
        }

        // Sanitize host and mailbox to prevent injection via } or other control characters
        $host = preg_replace('/[{}\/\\\\\x00-\x1f]/', '', $host);
        $mailbox = preg_replace('/[{}\x00-\x1f]/', '', $mailbox);

        return "{{$host}:{$port}{$flags}}{$mailbox}";
    }

    /**
     * Parse a single IMAP message into an InboundMessage.
     */
    protected function parseImapMessage($connection, int $uid): ?InboundMessage
    {
        $overview = $this->downloaded(imap_fetch_overview($connection, (string) $uid, FT_UID));

        // The one call that takes only a message number, so look it up just before.
        $number = imap_msgno($connection, $uid);
        $header = $number > 0 ? imap_headerinfo($connection, $number) : false;
        if (! $header) {
            return null;
        }

        $rawHeaders = $this->downloaded(imap_fetchheader($connection, $uid, FT_UID));

        // Extract sender
        $sender = $this->sender($header);

        // Extract recipient
        $toAddress = $header->to[0] ?? null;
        $toEmail = $toAddress ? ($toAddress->mailbox.'@'.$toAddress->host) : '';

        // Extract subject (decode if MIME-encoded)
        $subject = '';
        if (! empty($overview[0]->subject)) {
            $decoded = imap_mime_header_decode($overview[0]->subject);
            $subject = implode('', array_map(fn ($part) => $part->text, $decoded));
        }

        // Parse headers for In-Reply-To and References
        $headers = $this->parseRawHeaders($rawHeaders);

        // Extract body
        $structure = $this->downloaded(imap_fetchstructure($connection, $uid, FT_UID));
        $bodyText = null;
        $bodyHtml = null;
        $attachments = [];

        $this->parseStructure($connection, $uid, $structure, '', $bodyText, $bodyHtml, $attachments);

        return new InboundMessage(
            fromEmail: $sender['email'],
            fromName: $sender['name'],
            toEmail: $toEmail,
            subject: $subject,
            bodyText: $bodyText,
            bodyHtml: $bodyHtml,
            messageId: $headers['Message-ID'] ?? ($header->message_id ?? null),
            inReplyTo: $headers['In-Reply-To'] ?? ($header->in_reply_to ?? null),
            references: $headers['References'] ?? ($header->references ?? null),
            headers: $headers,
            attachments: $attachments,
            authentication: $this->authentication($rawHeaders),
        );
    }

    /** The result of a download, which the IMAP functions give as false when it failed. */
    private function downloaded(mixed $result): mixed
    {
        return $result !== false ? $result : throw new \RuntimeException('The message could not be downloaded completely.');
    }

    /**
     * The one mailbox in the From header. With several, or none, the message
     * has no identified sender and the name holds the header's text.
     *
     * @return array{email: string, name: string|null}
     */
    protected function sender(object $header): array
    {
        $from = $header->from ?? [];
        $email = count($from) === 1 && isset($from[0]->mailbox, $from[0]->host) ? $from[0]->mailbox.'@'.$from[0]->host : '';
        $name = $email !== '' ? ($from[0]->personal ?? '') : ($header->fromaddress ?? '');

        return ['email' => $email, 'name' => $name !== '' ? mb_substr($this->decodeMimeString($name), 0, 255) : null];
    }

    /**
     * Sender authentication from the topmost Authentication-Results header,
     * the one the mailbox's own server added on delivery. Headers below it
     * arrived with the message and could have been written by the sender.
     */
    public function authentication(string $rawHeaders): ?array
    {
        $ordered = [];
        foreach (preg_split('/\r?\n(?![ \t])/', $rawHeaders) ?: [] as $field) {
            $colon = strpos($field, ':');
            if ($colon !== false) {
                $ordered[] = [substr($field, 0, $colon), trim(preg_replace('/\r?\n[ \t]+/', ' ', substr($field, $colon + 1)))];
            }
        }

        return SenderAuthentication::fromOrderedHeaders($ordered);
    }

    /**
     * Parse raw email headers into key => value pairs.
     */
    protected function parseRawHeaders(string $rawHeaders): array
    {
        $headers = [];
        $lines = preg_split('/\r?\n/', $rawHeaders);
        $currentKey = '';
        $currentValue = '';

        foreach ($lines as $line) {
            if (empty(trim($line))) {
                continue;
            }

            // Continuation line (starts with whitespace)
            if (preg_match('/^\s+/', $line)) {
                $currentValue .= ' '.trim($line);

                continue;
            }

            // Save previous header
            if ($currentKey) {
                $headers[$currentKey] = trim($currentValue);
            }

            // Parse new header line
            $colonPos = strpos($line, ':');
            if ($colonPos !== false) {
                $currentKey = trim(substr($line, 0, $colonPos));
                $currentValue = trim(substr($line, $colonPos + 1));
            }
        }

        // Save last header
        if ($currentKey) {
            $headers[$currentKey] = trim($currentValue);
        }

        return $headers;
    }

    /**
     * Recursively parse the MIME structure to extract body and attachments.
     */
    protected function parseStructure(
        $connection,
        int $uid,
        object $structure,
        string $partNumber,
        ?string &$bodyText,
        ?string &$bodyHtml,
        array &$attachments,
    ): void {
        // Multipart message
        if (! empty($structure->parts)) {
            foreach ($structure->parts as $index => $part) {
                $subPartNumber = $partNumber ? "{$partNumber}.".($index + 1) : (string) ($index + 1);
                $this->parseStructure($connection, $uid, $part, $subPartNumber, $bodyText, $bodyHtml, $attachments);
            }

            return;
        }

        // Single part — determine if it is body text, html, or attachment
        $isAttachment = false;
        $filename = null;

        // Check disposition
        if (! empty($structure->disposition) && strtolower($structure->disposition) === 'attachment') {
            $isAttachment = true;
        }

        // Check dparameters for filename
        if (! empty($structure->dparameters)) {
            foreach ($structure->dparameters as $param) {
                if (strtolower($param->attribute) === 'filename') {
                    $filename = $param->value;
                    $isAttachment = true;
                }
            }
        }

        // Check parameters for name
        if (! empty($structure->parameters)) {
            foreach ($structure->parameters as $param) {
                if (strtolower($param->attribute) === 'name') {
                    $filename = $filename ?? $param->value;
                }
            }
        }

        // Fetch the part content. FT_PEEK leaves the message unread.
        $content = $this->downloaded($partNumber
            ? imap_fetchbody($connection, $uid, $partNumber, FT_UID | FT_PEEK)
            : imap_body($connection, $uid, FT_UID | FT_PEEK));

        // Decode based on encoding
        $content = $this->decodePartContent($content, $structure->encoding ?? 0);

        if ($isAttachment && $filename) {
            $attachments[] = [
                'filename' => $this->decodeMimeString($filename),
                'content' => $content,
                'contentType' => $this->getPartContentType($structure),
                'size' => strlen($content),
            ];
        } elseif (($structure->type ?? 0) === 0) {
            // Text type
            $subtype = strtolower($structure->subtype ?? 'plain');

            if ($subtype === 'plain' && $bodyText === null) {
                $bodyText = $this->convertCharset($content, $structure);
            } elseif ($subtype === 'html' && $bodyHtml === null) {
                $bodyHtml = $this->convertCharset($content, $structure);
            }
        }
    }

    /**
     * Decode part content based on the IMAP encoding type.
     */
    protected function decodePartContent(string $content, int $encoding): string
    {
        return match ($encoding) {
            0 => $content,                           // 7BIT
            1 => $content,                           // 8BIT
            2 => $content,                           // BINARY
            3 => base64_decode($content, true) ?: $content,   // BASE64
            4 => quoted_printable_decode($content),  // QUOTED-PRINTABLE
            default => $content,
        };
    }

    /**
     * Get the content type string from a structure part.
     */
    protected function getPartContentType(object $structure): string
    {
        $types = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'model', 'other'];
        $type = $types[$structure->type ?? 8] ?? 'other';
        $subtype = strtolower($structure->subtype ?? 'octet-stream');

        return "{$type}/{$subtype}";
    }

    /**
     * Convert content charset to UTF-8 if needed.
     */
    protected function convertCharset(string $content, object $structure): string
    {
        $charset = 'UTF-8';

        if (! empty($structure->parameters)) {
            foreach ($structure->parameters as $param) {
                if (strtolower($param->attribute) === 'charset') {
                    $charset = strtoupper($param->value);
                    break;
                }
            }
        }

        if ($charset !== 'UTF-8' && $charset !== 'US-ASCII') {
            $converted = @iconv($charset, 'UTF-8//TRANSLIT', $content);
            if ($converted !== false) {
                return $converted;
            }
        }

        return $content;
    }

    /**
     * Decode a MIME-encoded string (e.g., =?UTF-8?Q?Subject?=).
     */
    protected function decodeMimeString(string $string): string
    {
        $decoded = imap_mime_header_decode($string);
        $result = '';

        foreach ($decoded as $part) {
            $result .= $part->text;
        }

        return $result;
    }
}

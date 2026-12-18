<?php

namespace Escalated\Laravel\Mail;

/**
 * Pure helpers for RFC 5322 Message-ID threading and signed Reply-To
 * addresses. Mirrors the NestJS reference
 * `escalated-nestjs/src/services/email/message-id.ts` and the Spring /
 * WordPress / .NET / Phoenix ports.
 *
 * ## Message-ID format
 *   <ticket-{ticketId}@{domain}>             initial ticket email
 *   <ticket-{ticketId}-reply-{replyId}@{domain}>  agent reply
 *
 * ## Signed Reply-To format
 *   reply+{ticketId}.{hmac8}@{domain}
 *
 * The signed Reply-To carries ticket identity even when clients strip
 * our Message-ID / In-Reply-To headers — the inbound provider webhook
 * verifies the 8-char HMAC-SHA256 prefix before routing a reply to
 * its ticket.
 *
 * ## Agent Reply-To format (agent reply by email)
 *   reply+{ticketId}.a{userId}.{mac16}@{domain}
 *
 * Given only to a staff member's notifications. It names the ticket and
 * the recipient, and the MAC (the first 16 hex characters of
 * HMAC-SHA256 over "{ticketId}|{userId}|agent") binds the two, so it
 * cannot be edited to point at another ticket or another person. The
 * requester format above is unchanged.
 */
class MessageIdUtil
{
    /**
     * Build an RFC 5322 Message-ID. Pass `null` for `$replyId` on the
     * initial ticket email; the `-reply-{id}` tail is appended only
     * when `$replyId` is non-null.
     */
    public static function buildMessageId(int $ticketId, ?int $replyId, string $domain): string
    {
        $body = $replyId !== null
            ? sprintf('ticket-%d-reply-%d', $ticketId, $replyId)
            : sprintf('ticket-%d', $ticketId);

        return sprintf('<%s@%s>', $body, $domain);
    }

    /**
     * Extract the ticket id from a Message-ID we issued. Accepts the
     * header value with or without angle brackets. Returns `null` when
     * the input doesn't match our shape.
     */
    public static function parseTicketIdFromMessageId(?string $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (preg_match('/ticket-(\d+)(?:-reply-\d+)?@/i', $raw, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Build a signed Reply-To address of the form
     * `reply+{ticketId}.{hmac8}@{domain}`.
     */
    public static function buildReplyTo(int $ticketId, string $secret, string $domain): string
    {
        return sprintf('reply+%d.%s@%s', $ticketId, self::sign($ticketId, $secret), $domain);
    }

    /**
     * Verify a reply-to address (full `local@domain` or just the local
     * part). Returns the ticket id on match, `null` otherwise. Uses
     * `hash_equals` for timing-safe comparison.
     */
    public static function verifyReplyTo(?string $address, string $secret): ?int
    {
        if ($address === null || $address === '') {
            return null;
        }
        $at = strpos($address, '@');
        $local = $at !== false ? substr($address, 0, $at) : $address;
        if (! preg_match('/^reply\+(\d+)\.([a-f0-9]{8})$/i', $local, $m)) {
            return null;
        }
        $ticketId = (int) $m[1];
        $expected = self::sign($ticketId, $secret);

        return hash_equals(strtolower($expected), strtolower($m[2])) ? $ticketId : null;
    }

    /**
     * Hex characters of HMAC-SHA256 kept in an agent Reply-To (64 bits).
     * Long enough that guessing one is not practical, short enough that
     * the local part stays under the 64-character limit for most ids.
     */
    public const AGENT_MAC_LENGTH = 16;

    /**
     * User ids that may appear in an agent Reply-To. Anything else would
     * not be a valid email local part, so such a user keeps the requester
     * format instead.
     */
    protected const AGENT_USER_ID_PATTERN = '[A-Za-z0-9-]{1,64}';

    /**
     * Build an agent Reply-To address of the form
     * `reply+{ticketId}.a{userId}.{mac16}@{domain}`, or null when the
     * user id cannot be written into an address.
     */
    public static function buildAgentReplyTo(int $ticketId, int|string $userId, string $secret, string $domain): ?string
    {
        $userId = (string) $userId;
        if (! preg_match('/^'.self::AGENT_USER_ID_PATTERN.'$/', $userId)) {
            return null;
        }

        return sprintf('reply+%d.a%s.%s@%s', $ticketId, $userId, self::signAgent($ticketId, $userId, $secret), $domain);
    }

    /**
     * Whether an address has the agent Reply-To shape. Says nothing about
     * whether its MAC is valid: use {@see verifyAgentReplyTo()} for that.
     */
    public static function isAgentReplyTo(?string $address): bool
    {
        return self::parseAgentReplyTo($address) !== null;
    }

    /**
     * Verify an agent Reply-To (full address or local part). Returns
     * `[ticketId, userId]` when the MAC matches, `null` otherwise. The user
     * id is returned as a string; it may be an integer, a UUID or a ULID.
     *
     * @return array{0: int, 1: string}|null
     */
    public static function verifyAgentReplyTo(?string $address, string $secret): ?array
    {
        if ($secret === '') {
            return null;
        }
        $parsed = self::parseAgentReplyTo($address);
        if ($parsed === null) {
            return null;
        }
        [$ticketId, $userId, $mac] = $parsed;

        return hash_equals(self::signAgent($ticketId, $userId, $secret), strtolower($mac))
            ? [$ticketId, $userId]
            : null;
    }

    /**
     * @return array{0: int, 1: string, 2: string}|null
     */
    protected static function parseAgentReplyTo(?string $address): ?array
    {
        if ($address === null || $address === '') {
            return null;
        }
        $at = strrpos($address, '@');
        $local = $at !== false ? substr($address, 0, $at) : $address;
        $pattern = '/^reply\+(\d+)\.a('.self::AGENT_USER_ID_PATTERN.')\.([a-f0-9]{'.self::AGENT_MAC_LENGTH.'})$/i';
        if (! preg_match($pattern, $local, $m)) {
            return null;
        }

        return [(int) $m[1], $m[2], $m[3]];
    }

    /**
     * MAC for an agent Reply-To: HMAC-SHA256 over "{ticketId}|{userId}|agent",
     * first AGENT_MAC_LENGTH hex characters. The "agent" suffix keeps it
     * from ever equalling a MAC made for another purpose with the same key.
     */
    protected static function signAgent(int $ticketId, string $userId, string $secret): string
    {
        return substr(hash_hmac('sha256', $ticketId.'|'.$userId.'|agent', $secret), 0, self::AGENT_MAC_LENGTH);
    }

    /**
     * 8-character HMAC-SHA256 prefix over the ticket id.
     */
    private static function sign(int $ticketId, string $secret): string
    {
        return substr(hash_hmac('sha256', (string) $ticketId, $secret), 0, 8);
    }
}

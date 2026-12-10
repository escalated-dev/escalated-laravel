<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\EscalatedSettings;

/**
 * Inbound email options an admin can change on the Settings page.
 *
 * Each one reads the stored setting first and falls back to
 * config('escalated.inbound_email.*'), so a host that never opens the
 * Settings page keeps whatever its config says.
 *
 * Setting key                           Config key (escalated.inbound_email.)
 * agent_replies_enabled                 agent_replies.enabled
 * agent_replies_require_authentication  agent_replies.require_authentication
 * agent_replies_allowed_domains         agent_replies.allowed_domains
 * agent_replies_notify_on_rejection     agent_replies.notify_on_rejection
 * reopen_on_requester_reply             reopen_on_reply.requester
 * reopen_on_agent_reply                 reopen_on_reply.agent
 * strip_quoted_requester_replies        strip_quoted_requester_replies
 */
final class InboundEmailSettings
{
    /** Reopen a resolved or closed ticket. */
    public const REOPEN_ALWAYS = 'always';

    /** Reopen a resolved ticket; leave a closed one closed. */
    public const REOPEN_RESOLVED_ONLY = 'resolved_only';

    /** Never change the status. */
    public const REOPEN_NEVER = 'never';

    public const REOPEN_MODES = [self::REOPEN_ALWAYS, self::REOPEN_RESOLVED_ONLY, self::REOPEN_NEVER];

    /** Defaults when neither a setting nor config gives a valid value. */
    protected const REOPEN_DEFAULTS = ['requester' => self::REOPEN_ALWAYS, 'agent' => self::REOPEN_NEVER];

    public static function agentRepliesEnabled(): bool
    {
        return EscalatedSettings::getBool('agent_replies_enabled', (bool) config('escalated.inbound_email.agent_replies.enabled', false));
    }

    public static function agentRepliesRequireAuthentication(): bool
    {
        return EscalatedSettings::getBool('agent_replies_require_authentication', (bool) config('escalated.inbound_email.agent_replies.require_authentication', true));
    }

    public static function agentRepliesNotifyOnRejection(): bool
    {
        return EscalatedSettings::getBool('agent_replies_notify_on_rejection', (bool) config('escalated.inbound_email.agent_replies.notify_on_rejection', true));
    }

    /**
     * Sender domains allowed to post agent replies, lower-cased. Empty
     * means any domain. Stored as text separated by commas, spaces or new
     * lines; config gives an array (a string is accepted too).
     *
     * @return list<string>
     */
    public static function agentRepliesAllowedDomains(): array
    {
        $stored = EscalatedSettings::get('agent_replies_allowed_domains');
        $value = $stored ?? config('escalated.inbound_email.agent_replies.allowed_domains', []);

        return self::parseDomains($value);
    }

    /**
     * Authentication-Results authserv-ids to trust (config only). Empty
     * means the first Authentication-Results header is trusted whatever it
     * names. See docs/inbound-email.md.
     *
     * @return list<string>
     */
    public static function trustedAuthservIds(): array
    {
        return self::parseDomains(config('escalated.inbound_email.agent_replies.trusted_authserv_ids', []));
    }

    /**
     * How an emailed reply changes a resolved or closed ticket.
     *
     * @param  'requester'|'agent'  $kind
     * @return 'always'|'resolved_only'|'never'
     */
    public static function reopenOnReply(string $kind): string
    {
        $default = self::REOPEN_DEFAULTS[$kind] ?? self::REOPEN_NEVER;
        $configured = config("escalated.inbound_email.reopen_on_reply.{$kind}", $default);
        $configured = in_array($configured, self::REOPEN_MODES, true) ? $configured : $default;

        $stored = EscalatedSettings::get("reopen_on_{$kind}_reply");

        return in_array($stored, self::REOPEN_MODES, true) ? $stored : $configured;
    }

    /**
     * Whether quoted history is cut from a requester's emailed reply. An
     * agent's emailed reply is always cut.
     */
    public static function stripQuotedRequesterReplies(): bool
    {
        return EscalatedSettings::getBool('strip_quoted_requester_replies', (bool) config('escalated.inbound_email.strip_quoted_requester_replies', false));
    }

    /**
     * Whether notifications carry the "reply above this line" marker. Only
     * when something cuts at it, so mail is unchanged for installs that use
     * neither option.
     */
    public static function replyMarkerEnabled(): bool
    {
        return self::agentRepliesEnabled() || self::stripQuotedRequesterReplies();
    }

    /**
     * @return list<string>
     */
    public static function parseDomains(mixed $value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter(array_map(
            fn ($item) => strtolower(trim((string) $item, " \t\n\r\0\x0B@.")),
            $items ?: [],
        ), fn ($item) => $item !== '')));
    }
}

<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Support\Facades\Route;

/**
 * The MCP server's admin settings (Admin > Settings > MCP), read from the
 * settings store with config('escalated.mcp.*') as the fallback until an
 * admin saves them. Every setting is off-safe: an install that cannot read
 * the settings table gets the config values.
 */
final class McpSettings
{
    public const ENABLED = 'mcp_enabled';

    public const ALLOW_CUSTOMER_REPLIES = 'mcp_allow_customer_replies';

    public const ALLOW_TICKET_UPDATES = 'mcp_allow_ticket_updates';

    /** The token kind (api_tokens.kind) of tokens made on the connect page. */
    public const TOKEN_KIND = 'mcp';

    /** Prefix of the names of those tokens. */
    public const TOKEN_NAME_PREFIX = 'MCP: ';

    public static function enabled(): bool
    {
        return self::bool(self::ENABLED, (bool) config('escalated.mcp.enabled', false));
    }

    public static function allowCustomerReplies(): bool
    {
        return self::bool(self::ALLOW_CUSTOMER_REPLIES, (bool) config('escalated.mcp.allow_customer_replies', false));
    }

    public static function allowTicketUpdates(): bool
    {
        return self::bool(self::ALLOW_TICKET_UPDATES, (bool) config('escalated.mcp.allow_ticket_updates', true));
    }

    /** @return array{mcp_enabled: bool, mcp_allow_customer_replies: bool, mcp_allow_ticket_updates: bool} */
    public static function all(): array
    {
        return [
            self::ENABLED => self::enabled(),
            self::ALLOW_CUSTOMER_REPLIES => self::allowCustomerReplies(),
            self::ALLOW_TICKET_UPDATES => self::allowTicketUpdates(),
        ];
    }

    /** The endpoint URL an MCP client connects to. */
    public static function endpointUrl(): string
    {
        return Route::has('escalated.api.mcp')
            ? route('escalated.api.mcp')
            : url(trim((string) config('escalated.api.prefix', 'support/api/v1'), '/').'/mcp');
    }

    private static function bool(string $key, bool $default): bool
    {
        try {
            return EscalatedSettings::getBool($key, $default);
        } catch (\Throwable) {
            // The settings table may not exist yet.
            return $default;
        }
    }
}

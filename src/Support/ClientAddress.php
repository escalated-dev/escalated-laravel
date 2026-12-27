<?php

namespace Escalated\Laravel\Support;

/**
 * The part of a client's address that per-client limits are keyed on: the
 * whole IPv4 address, or the /64 network of an IPv6 one. A single IPv6 host
 * usually holds a whole /64 and can send from any address in it.
 */
final class ClientAddress
{
    public static function key(?string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return (string) $ip;
        }

        // ::ffff:192.0.2.1 is an IPv4 client on a dual-stack socket.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}

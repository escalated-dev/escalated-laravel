<?php

namespace Escalated\Laravel\Mail;

/**
 * Reads the mailboxes in an RFC 5322 address header (From, To).
 *
 * Text in a quoted display name or a comment is never taken for an address.
 * One pass over the value; a quote, comment or angle bracket that is never
 * closed is ordinary text, as providers also hand over decoded names.
 */
final class AddressParser
{
    /**
     * The one sender of a message. When the value names several mailboxes, or
     * none, the email is empty and the name holds the text as it was sent, so
     * nobody is taken for the sender.
     *
     * @return array{email: string, name: string}
     */
    public static function sender(string $value): array
    {
        $mailboxes = self::parse($value);

        return count($mailboxes) === 1 && $mailboxes[0]['email'] !== ''
            ? $mailboxes[0]
            : ['email' => '', 'name' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $value)), 0, 255)];
    }

    /** The first address in a recipient list, or an empty string. */
    public static function firstEmail(string $value): string
    {
        foreach (self::parse($value) as $mailbox) {
            if ($mailbox['email'] !== '') {
                return $mailbox['email'];
            }
        }

        return '';
    }

    /**
     * Every mailbox in the value. A mailbox whose address cannot be told
     * apart (two bracketed addresses under one name, or an entry with an @
     * that is not exactly an address) has an empty email.
     *
     * @return list<array{email: string, name: string}>
     */
    public static function parse(string $value): array
    {
        $value = mb_scrub($value, 'UTF-8');
        $length = strlen($value);
        $mailboxes = [];
        // $name is for display; $bare keeps quotes, for an address without brackets.
        $name = $bare = '';
        $angles = [];
        // Whether $bare has an @ outside quotes.
        $at = false;
        $unclosed = [];

        for ($i = 0; $i <= $length; $i++) {
            $char = $i < $length ? $value[$i] : ',';

            if ($i === $length || $char === ',' || $char === ';') {
                $email = $angles === [] ? self::address($bare) : (count($angles) === 1 && ! str_contains($bare, '@') ? self::address($angles[0]) : '');
                if ($angles !== [] || $email !== '' || $at) {
                    $mailboxes[] = ['email' => $email, 'name' => $angles === [] ? '' : self::clean($name)];
                    $name = $bare = '';
                    $angles = [];
                    $at = false;
                } else {
                    // "Doe, Jane <jane@example.com>": still part of the name.
                    $name .= $char;
                    $bare = '';
                }

                continue;
            }

            if (($char === '"' || $char === '(' || $char === '<') && ! isset($unclosed[$char])) {
                $end = self::closing($value, $i, $length);
                if ($end === null) {
                    $unclosed[$char] = true;
                } else {
                    $inner = substr($value, $i + 1, $end - $i - 1);
                    if ($char === '"') {
                        $name .= preg_replace('/\\\\(.)/s', '$1', $inner);
                        $bare .= '"'.$inner.'"';
                    } elseif ($char === '<') {
                        $angles[] = $inner;
                        // From here on, $bare is what follows the brackets.
                        $bare = '';
                        $at = false;
                    }
                    $i = $end;

                    continue;
                }
            }

            $name .= $char;
            // "Team: a@example.com, b@example.com;" names a group first.
            if ($char === ':' && ! $at) {
                $bare = '';
            } else {
                $bare .= $char;
                $at = $at || $char === '@';
            }
        }

        return $mailboxes;
    }

    /** Position of the character that closes the quote, comment or bracket opened at $start. */
    private static function closing(string $value, int $start, int $length): ?int
    {
        $open = $value[$start];
        $depth = 1;
        $quoted = false;

        for ($i = $start + 1; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '\\' && ($open !== '<' || $quoted)) {
                $i++;
            } elseif ($open === '"') {
                if ($char === '"') {
                    return $i;
                }
            } elseif ($open === '(') {
                $depth += ['(' => 1, ')' => -1][$char] ?? 0;
                if ($depth === 0) {
                    return $i;
                }
            } elseif ($char === '"') {
                $quoted = ! $quoted;
            } elseif ($char === '>' && ! $quoted) {
                return $i;
            }
        }

        return null;
    }

    /** The address in the text, or an empty string when it is not exactly one. */
    private static function address(string $text): string
    {
        $text = trim($text);

        return preg_match('/^(?:"(?:[^"\\\\\x00-\x1F]|\\\\[^\x00-\x1F])*+"|[^\s"<>()@,;:\\\\]++)@[^\s"<>()@,;:\\\\]++$/D', $text) === 1
            ? $text
            : '';
    }

    private static function clean(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $name));
    }
}

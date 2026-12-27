<?php

namespace Escalated\Laravel\Mail;

use Illuminate\Support\HtmlString;

/**
 * User-supplied text for a Markdown mail template or MailMessage line.
 *
 * Every ASCII punctuation character becomes a numeric character reference,
 * which Markdown shows as the character itself and never reads as syntax.
 * The plain-text part of the mail decodes the same references, so it reads
 * exactly as the text was written. Text that needs no change is returned as
 * the plain string it was.
 */
final class MarkdownText
{
    /** One line, such as a subject or a name: line breaks become spaces. */
    public static function inline(?string $text): HtmlString|string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', (string) $text));

        return self::result($text, self::escape($text));
    }

    /** A message body: line breaks and blank lines are kept. */
    public static function block(?string $text): HtmlString|string
    {
        $text = trim((string) $text, "\r\n");
        $lines = array_map(function (string $line) {
            $line = rtrim($line);
            $content = ltrim($line, " \t");
            $indent = str_repeat('&#32;', strlen($line) - strlen($content));

            return $content === '' ? '' : $indent.self::escape($content).'  ';
        }, preg_split('/\r\n|\r|\n/', $text) ?: []);

        return self::result($text, rtrim(implode("\n", $lines)));
    }

    private static function result(string $text, string $escaped): HtmlString|string
    {
        return $escaped === $text ? $text : new HtmlString($escaped);
    }

    private static function escape(string $text): string
    {
        return (string) preg_replace_callback(
            '/[!-\/:-@\[-`{-~]/',
            fn (array $match) => '&#'.ord($match[0]).';',
            $text,
        );
    }
}

<?php

namespace Escalated\Laravel\Mail;

/**
 * Cuts the quoted history off an emailed reply, so only the new text is
 * saved on the ticket.
 *
 * The cut is made at the earliest of:
 *
 *  1. the marker line every notification carries while agent replies or
 *     requester stripping are on: "##- Reply above this line -##" (the
 *     words are translated; any line between "##-" and "-##" counts);
 *  2. a "-----Original Message-----" line (Outlook desktop, Lotus);
 *  3. an "On <date>, <name> wrote:" line (Gmail, Apple Mail, Thunderbird),
 *     also when a client wraps it over two or three lines or quotes it
 *     with ">";
 *  4. an Outlook header block: a "From:" line followed within four lines
 *     by "Sent:" or "Date:", together with the "____" rule above it.
 *
 * Lines 2 to 4 are also matched in German, French, Spanish, Dutch and
 * Italian. Text above the cut is kept as written. If nothing is left
 * above the cut (someone replied below the quote), the body is kept whole
 * by default rather than losing what they wrote.
 *
 * HTML bodies are cut with the DOM: at the first quote container Gmail,
 * Apple Mail or Outlook writes (gmail_quote, blockquote type=cite,
 * divRplyFwdMsg, the Outlook border-top header div) or the first text
 * matching the lines above. The markup above the cut keeps its formatting.
 *
 * Agent replies pass keepWholeIfEmpty: false, so a reply with nothing
 * above the quote comes back empty and is rejected instead of posting
 * the quoted notification back to the customer.
 */
final class QuotedReply
{
    /** A marker line, possibly quoted with ">" by the replying client. */
    public const MARKER_PATTERN = '/^[\s>\x{FEFF}\x{200B}]*##-.*-##\s*$/u';

    protected const ORIGINAL_MESSAGE_PATTERN = '/^[\s>]*-{2,}\s*(Original Message|Ursprüngliche Nachricht|Message d\'origine|Mensaje original|Oorspronkelijk bericht|Messaggio originale)\s*-{2,}\s*$/iu';

    /** A complete attribution line ending in "wrote:" (or a translation). */
    protected const WROTE_PATTERN = '/^[\s>]*(On|Am|Le|El|Op|Il)\s.+(wrote|schrieb|a écrit|escribió|schreef|ha scritto)\s*:\s*$/iu';

    protected const WROTE_START_PATTERN = '/^[\s>]*(On|Am|Le|El|Op|Il)\s.+/iu';

    protected const WROTE_END_PATTERN = '/(wrote|schrieb|a écrit|escribió|schreef|ha scritto)\s*:\s*$/iu';

    protected const HEADER_FROM_PATTERN = '/^[\s>]*\*?(From|Von|De|Van|Da)\s*:\*?\s*\S/iu';

    protected const HEADER_SENT_PATTERN = '/^[\s>]*\*?(Sent|Date|Gesendet|Datum|Envoyé|Enviado|Fecha|Verzonden|Inviato|Data)\s*:\*?\s*\S/iu';

    protected const RULE_PATTERN = '/^[\s>]*_{8,}\s*$/';

    /** The marker line put at the top of notifications. */
    public static function markerLine(): string
    {
        return '##- '.__('escalated::emails.reply_marker').' -##';
    }

    /**
     * Cut quoted history from a plain-text body.
     */
    public static function stripText(string $text, bool $keepWholeIfEmpty = true): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $cut = self::cutLine($lines);
        if ($cut === null) {
            return $text;
        }

        $kept = rtrim(implode("\n", array_slice($lines, 0, $cut)));
        if (trim($kept) === '') {
            return $keepWholeIfEmpty ? $text : '';
        }

        return $kept;
    }

    /**
     * Cut quoted history from an HTML body.
     */
    public static function stripHtml(string $html, bool $keepWholeIfEmpty = true): string
    {
        if (trim($html) === '' || ! class_exists(\DOMDocument::class)) {
            return $html;
        }

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"?><div id="escalated-quoted-reply-root">'.HtmlSanitizer::limitAttributes($html).'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? $document->getElementById('escalated-quoted-reply-root') : null;
        if ($root === null) {
            return $html;
        }

        // A full document (Outlook, Apple Mail): work inside its <body>.
        $body = $root->getElementsByTagName('body')->item(0);
        $root = $body ?? $root;

        $start = self::firstQuoteNode($root);
        if ($start === null) {
            return $html;
        }

        self::removeFrom($start, $root);
        foreach (iterator_to_array((new \DOMXPath($document))->query('//comment()')) as $comment) {
            $comment->parentNode->removeChild($comment);
        }

        $kept = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $kept .= $document->saveHTML($child);
        }
        $kept = rtrim($kept);
        if (trim(html_entity_decode(strip_tags($kept), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            return $keepWholeIfEmpty ? $html : '';
        }

        return $kept;
    }

    /**
     * Index of the first line of quoted history, or null.
     *
     * @param  list<string>  $lines
     */
    protected static function cutLine(array $lines): ?int
    {
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];

            if (preg_match(self::MARKER_PATTERN, $line) || preg_match(self::ORIGINAL_MESSAGE_PATTERN, $line)) {
                return self::includeRuleAbove($lines, $i);
            }

            if (preg_match(self::WROTE_PATTERN, $line)) {
                return $i;
            }

            // Gmail wraps a long attribution: "On ..., Name <" / "address> wrote:".
            if (preg_match(self::WROTE_START_PATTERN, $line)) {
                for ($j = $i + 1; $j <= min($i + 2, $count - 1); $j++) {
                    if (trim($lines[$j]) === '') {
                        break;
                    }
                    if (preg_match(self::WROTE_END_PATTERN, $lines[$j])) {
                        return $i;
                    }
                }
            }

            if (preg_match(self::HEADER_FROM_PATTERN, $line)) {
                for ($j = $i + 1; $j <= min($i + 4, $count - 1); $j++) {
                    if (preg_match(self::HEADER_SENT_PATTERN, $lines[$j])) {
                        return self::includeRuleAbove($lines, $i);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Move a cut up to an Outlook "________" rule just above it, skipping
     * blank lines between them.
     *
     * @param  list<string>  $lines
     */
    protected static function includeRuleAbove(array $lines, int $index): int
    {
        for ($k = $index - 1; $k >= 0; $k--) {
            if (trim($lines[$k]) === '') {
                continue;
            }

            return preg_match(self::RULE_PATTERN, $lines[$k]) ? $k : $index;
        }

        return $index;
    }

    protected static function firstQuoteNode(\DOMNode $root): ?\DOMNode
    {
        $stack = [$root];
        $order = [];
        // Depth-first, document order.
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node !== $root) {
                $order[] = $node;
            }
            if ($node->hasChildNodes()) {
                $children = iterator_to_array($node->childNodes);
                for ($c = count($children) - 1; $c >= 0; $c--) {
                    $stack[] = $children[$c];
                }
            }
        }

        foreach ($order as $node) {
            if ($node instanceof \DOMElement && self::isQuoteContainer($node)) {
                return $node;
            }
            if ($node instanceof \DOMText) {
                $lines = preg_split('/\r\n|\r|\n/', $node->wholeText) ?: [];
                foreach ($lines as $line) {
                    if (preg_match(self::MARKER_PATTERN, $line)
                        || preg_match(self::ORIGINAL_MESSAGE_PATTERN, $line)
                        || preg_match(self::WROTE_PATTERN, $line)) {
                        return $node;
                    }
                }
            }
        }

        return null;
    }

    protected static function isQuoteContainer(\DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        $class = ' '.strtolower((string) $element->getAttribute('class')).' ';
        $id = strtolower((string) $element->getAttribute('id'));
        $style = strtolower(preg_replace('/\s+/', '', (string) $element->getAttribute('style')));

        return str_contains($class, ' gmail_quote ')                                   // Gmail
            || ($tag === 'blockquote' && strtolower($element->getAttribute('type')) === 'cite') // Apple Mail, Thunderbird
            || str_contains($class, ' moz-cite-prefix ')                               // Thunderbird attribution
            || in_array($id, ['divrplyfwdmsg', 'appendonsend'], true)                  // Outlook on the web / new Outlook
            || str_contains($class, ' outlookmessageheader ')
            || ($tag === 'div' && str_contains($style, 'border:none;border-top:solid')); // Outlook desktop header block
    }

    /**
     * Remove a node and everything after it in document order, up to the root.
     */
    protected static function removeFrom(\DOMNode $node, \DOMNode $root): void
    {
        $current = $node;
        while ($current !== null && $current !== $root) {
            $parent = $current->parentNode;
            while ($current->nextSibling !== null) {
                $parent->removeChild($current->nextSibling);
            }
            if ($current === $node) {
                $parent->removeChild($current);
            }
            $current = $parent;
        }
    }
}

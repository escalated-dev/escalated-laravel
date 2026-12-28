<?php

namespace Escalated\Laravel\Mail;

/**
 * Reduces an email's HTML body to ordinary formatting.
 *
 * The body is parsed once and written out again from the tree, so only the
 * tags, attributes, style properties and URL schemes listed here can appear
 * in the result. Other tags are removed but their text is kept, except for
 * the elements in DROPPED_TAGS. The work grows linearly with the body.
 */
final class HtmlSanitizer
{
    private const TAGS = [
        'p', 'br', 'b', 'strong', 'i', 'em', 'u', 'a', 'ul', 'ol', 'li',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'img', 'hr', 'div',
        'span', 'sub', 'sup',
    ];

    private const VOID_TAGS = ['br', 'hr', 'img'];

    /** Elements whose content is not readable text. */
    private const DROPPED_TAGS = [
        'head', 'title', 'script', 'style', 'template', 'noscript', 'noframes',
        'noembed', 'iframe', 'object', 'embed', 'applet', 'svg', 'math', 'xmp',
    ];

    private const GLOBAL_ATTRIBUTES = ['style', 'title', 'dir', 'lang', 'align', 'valign', 'width', 'height', 'bgcolor'];

    private const TAG_ATTRIBUTES = [
        'a' => ['href'],
        'img' => ['src', 'alt'],
        'table' => ['border', 'cellpadding', 'cellspacing'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan'],
        'ol' => ['start', 'type'],
        'ul' => ['type'],
        'li' => ['value'],
    ];

    private const STYLE_PROPERTY = '/^(?:color|background-color|font(?:-(?:family|size|style|weight|variant))?|line-height|letter-spacing|text-(?:align|decoration|indent|transform)|vertical-align|white-space|word-break|word-wrap|overflow-wrap|direction|width|height|max-width|min-width|list-style-type|(?:margin|padding)(?:-(?:top|right|bottom|left))?|border(?:-(?:top|right|bottom|left))?(?:-(?:color|style|width))?|border-(?:collapse|spacing|radius))$/D';

    /** Far more than any mail client writes on one tag. */
    private const MAX_ATTRIBUTES = 50;

    /**
     * Rewrites every start tag with its first MAX_ATTRIBUTES attributes. The
     * parser compares each attribute of a tag with all the others, so a tag
     * with many thousands would keep it busy for minutes.
     *
     * The parser takes "/>" as the end of any element, but in HTML the slash
     * only counts on svg and math, and embed never has content. It is kept or
     * added there, so what follows is not read as part of the element, and
     * left out everywhere else.
     */
    public static function limitAttributes(string $html): string
    {
        return (string) preg_replace_callback(
            '~<([a-z][a-z0-9:_.-]*+)((?:[^>"\'=]++|=[ \t\r\n]*+(?:"[^"]*+"|\'[^\']*+\')|["\'=])*+)>?~i',
            function (array $tag) {
                $out = '<'.$tag[1];
                $offset = 0;
                for ($i = 0; $i < self::MAX_ATTRIBUTES && preg_match(
                    '~([a-z_:][a-z0-9:_.-]*+)(?:[ \t\r\n]*+=[ \t\r\n]*+(?|"([^"]*+)"|\'([^\']*+)\'|([^\s>]*+)))?~i',
                    $tag[2], $attribute, PREG_OFFSET_CAPTURE, $offset,
                ) === 1; $i++) {
                    $offset = $attribute[0][1] + strlen($attribute[0][0]);
                    $out .= ' '.$attribute[1][0];
                    if (isset($attribute[2])) {
                        $out .= '="'.strtr($attribute[2][0], ['"' => '&quot;', '<' => '&lt;', '>' => '&gt;']).'"';
                    }
                }

                $name = strtolower($tag[1]);
                $empty = $name === 'embed' || (in_array($name, ['svg', 'math'], true) && self::selfClosed($tag[2]));

                return $out.($empty ? '/>' : '>');
            },
            $html,
        );
    }

    /** Whether a tag ends in a slash that is not part of an unquoted attribute value. */
    private static function selfClosed(string $attributes): bool
    {
        if (! str_ends_with($attributes, '/')) {
            return false;
        }
        $last = strcspn(strrev($attributes), " \t\r\n\f\"'");

        return ! str_contains(substr($attributes, -$last), '=')
            && ! str_ends_with(rtrim(substr($attributes, 0, -$last)), '=');
    }

    public static function sanitize(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        // Plain ASCII with numeric references, so a <meta charset> in the
        // message cannot change how the text is read.
        $ascii = mb_encode_numericentity(
            self::limitAttributes(mb_scrub(str_replace("\0", '', $html), 'UTF-8')),
            [0x80, 0x10FFFF, 0, 0x1FFFFF],
            'UTF-8',
        );

        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // The wrapper keeps the parser from adding paragraphs of its own.
        $loaded = $document->loadHTML('<div>'.$ascii.'</div>', LIBXML_NONET | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return self::write($document);
    }

    private static function write(\DOMDocument $document): string
    {
        $wrapper = $document->getElementsByTagName('div')->item(0);
        $out = '';
        // Entries are nodes to write or closing tags already written out.
        $stack = [$document->documentElement];

        while ($stack !== []) {
            $node = array_pop($stack);

            if (is_string($node)) {
                $out .= $node;

                continue;
            }
            if ($node instanceof \DOMText) {
                $out .= htmlspecialchars($node->data, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

                continue;
            }
            if (! $node instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);
            if (in_array($tag, self::DROPPED_TAGS, true)) {
                continue;
            }
            if (in_array($tag, self::TAGS, true) && $node !== $wrapper) {
                $out .= '<'.$tag.self::attributes($node, $tag).'>';
                if (in_array($tag, self::VOID_TAGS, true)) {
                    continue;
                }
                $stack[] = '</'.$tag.'>';
            }
            for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
                $stack[] = $child;
            }
        }

        return $out;
    }

    private static function attributes(\DOMElement $element, string $tag): string
    {
        $out = '';
        foreach ([...self::GLOBAL_ATTRIBUTES, ...(self::TAG_ATTRIBUTES[$tag] ?? [])] as $name) {
            if (! $element->hasAttribute($name)) {
                continue;
            }
            $value = $element->getAttribute($name);
            $value = match ($name) {
                'href' => self::url($value, '/^(?:https?|mailto|tel):/i'),
                'src' => self::url($value, '/^(?:https?:|cid:|data:image\/(?:png|gif|jpe?g|webp);base64,)/i'),
                'style' => self::style($value),
                default => $value,
            };
            if ($value !== null) {
                $out .= ' '.$name.'="'.htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';
            }
        }

        return $out;
    }

    private static function url(string $value, string $allowed): ?string
    {
        // Browsers ignore these characters when they read the scheme.
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $value));

        return preg_match($allowed, $value) === 1 ? $value : null;
    }

    private static function style(string $value): ?string
    {
        $kept = [];
        foreach (explode(';', $value) as $declaration) {
            [$property, $setting] = array_pad(explode(':', $declaration, 2), 2, '');
            $property = strtolower(trim($property));
            $setting = trim($setting);

            if (preg_match(self::STYLE_PROPERTY, $property) !== 1
                || preg_match('/^[\w\s.,#%()"\'!+-]+$/Du', $setting) !== 1
                || preg_match('/url|expression|image|var\s*\(/i', $setting) === 1
                || (str_starts_with($property, 'margin') && preg_match('/-|calc/i', $setting) === 1)) {
                continue;
            }
            $kept[] = $property.': '.$setting;
        }

        return $kept === [] ? null : implode('; ', $kept);
    }
}

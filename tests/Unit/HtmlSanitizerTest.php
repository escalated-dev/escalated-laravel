<?php

use Escalated\Laravel\Mail\HtmlSanitizer;
use Escalated\Laravel\Mail\QuotedReply;

it('keeps ordinary email formatting', function (string $html) {
    expect(HtmlSanitizer::sanitize($html))->toBe($html);
})->with([
    '<p>Hello <b>world</b></p>',
    'Plain text, then <strong>bold</strong><br>and a line',
    '<p>Grüße aus Köln, 日本語 and 😀</p>',
    '<a href="https://example.com/a?b=1&amp;c=2">link</a> <a href="mailto:a@example.com">mail</a>',
    '<img width="10" src="cid:logo@example.com" alt="Logo">',
    '<table border="0" cellpadding="2"><tr><td style="color: #333; padding: 4px" align="left" colspan="2">x</td></tr></table>',
    '<ul><li>one</li><li>two</li></ul><blockquote>quoted</blockquote><pre>a  b
c</pre>',
    '<p>5 &lt; 6 &amp; 7 &gt; 2</p>',
]);

it('keeps only listed attributes and url schemes', function (string $html, string $expected) {
    expect(HtmlSanitizer::sanitize($html))->toBe($expected);
})->with([
    ['<img src="x"onerror="a()">', '<img>'],
    ['<img src="https://example.com/x.png"/onerror=a()>', '<img src="https://example.com/x.png">'],
    ['<a href="java&#115;cript:a()">x</a>', '<a>x</a>'],
    ["<a href=\"java\tscript:a()\">x</a>", '<a>x</a>'],
    ['<a href=" &#1;javascript:a()">x</a>', '<a>x</a>'],
    ['<a href="data:text/html,x">x</a>', '<a>x</a>'],
    ['<img src="data:image/svg+xml;base64,AAAA">', '<img>'],
    ['<img src="data:image/png;base64,AAAA">', '<img src="data:image/png;base64,AAAA">'],
    ['<p class="fixed" id="app" style="position:fixed;color:red;background:url(https://example.com/a)">x</p>', '<p style="color: red">x</p>'],
    ['<p style="margin-top:-500px;font-family:\'Segoe UI\', Arial">x</p>', '<p style="font-family: &#039;Segoe UI&#039;, Arial">x</p>'],
    ['<p title="&quot;&gt;&lt;script&gt;">x</p>', '<p title="&quot;&gt;&lt;script&gt;">x</p>'],
]);

it('drops scripts, styles and comments but keeps the text of other tags', function () {
    $html = '<html><head><title>T</title><meta charset="iso-8859-1"><style>p{}</style></head><body><!-- c --><center>Hällo</center><script>a()</script><svg><style><img src=x></style></svg></div><p>End</p></body></html>';

    expect(HtmlSanitizer::sanitize($html))->toBe('Hällo<p>End</p>');
});

it('keeps the content that follows a self-closed element', function (string $html, string $expected) {
    expect(HtmlSanitizer::sanitize($html))->toBe($expected);
})->with([
    ['<svg/><p>Body</p>', '<p>Body</p>'],
    ['<SVG width="1" height="1" /><p>Body</p>', '<p>Body</p>'],
    ['<svg width=1 /><p>Body</p>', '<p>Body</p>'],
    ['<math/><p>Body</p>', '<p>Body</p>'],
    ['<svg><path d="M0"/><g/><title/><style/></svg><p>Body</p>', '<p>Body</p>'],
    ['<embed src="https://example.com/a"><p>Body</p>', '<p>Body</p>'],
    ['<br/><p>Body</p>', '<br><p>Body</p>'],
    ['<img src="cid:logo"/><p>Body</p>', '<img src="cid:logo"><p>Body</p>'],
    // The slash means nothing on ordinary elements or in an unquoted value.
    ['<b/><i>Body</i>', '<b><i>Body</i></b>'],
    ['<svg width=1/><p>Body</p></svg><p>End</p>', '<p>End</p>'],
    ['<svg width= /><p>Body</p></svg><p>End</p>', '<p>End</p>'],
]);

it('drops the content of a script or style written with a slash', function (string $tag) {
    expect(HtmlSanitizer::sanitize("<{$tag}/>dropped</{$tag}><p>Body</p>"))->toBe('<p>Body</p>');
})->with(['script', 'style', 'iframe', 'object', 'title', 'template', 'noscript']);

it('keeps the text around comments, raw text and stray brackets', function (string $html, string $expected) {
    expect(HtmlSanitizer::sanitize($html))->toBe($expected);
})->with([
    ['<p>Before</p><!-- x<y --><p>After</p>', '<p>Before</p><p>After</p>'],
    ['<!-- it\'s <b title="> --><p>After</p>', '<p>After</p>'],
    ['<!--><p>After</p>', '<p>After</p>'],
    ['<!---><p>After</p>', '<p>After</p>'],
    ['<!-- x --!><p>After</p>', '<p>After</p>'],
    ['<!--[if mso]><p>Outlook</p><![endif]--><![if !mso]><p>After</p><![endif]>', '<p>After</p>'],
    ['<!--[if !mso]><!--><p>After</p><!--<![endif]-->', '<p>After</p>'],
    ['<![CDATA[ x<y > z ]]><p>After</p>', '<p>After</p>'],
    ['<![CDATA[ x><p>After</p>', '<p>After</p>'],
    ['<?xml version="1.0" encoding="UTF-16"?><p>After</p>', '<p>After</p>'],
    ['<!DOCTYPE html><p>After</p>', '<p>After</p>'],
    ['<style>a<b { content: "x" }</style><p>After</p>', '<p>After</p>'],
    ['<script>if (a<b) { c = "</p>"; d = \'<!--\' }</script ><p>After</p>', '<p>After</p>'],
    ['<title>a<b "</title><p>After</p>', '<p>After</p>'],
    ['<xmp>a<b "</xmp><iframe>a<b "</iframe><noembed>a<b "</noembed><noframes>a<b "</noframes><p>After</p>', '<p>After</p>'],
    ['<textarea>1 <b "2</textarea><p>After</p>', '1 &lt;b "2<p>After</p>'],
    ['<svg><style>a<b "</style><title>x</title></svg><p>After</p>', '<p>After</p>'],
    ['<svg><style></svg><p>After</p>', '<p>After</p>'],
    ['<svg><script></svg><p>After</p><style>a</style><p>End</p>', '<p>After</p><p>End</p>'],
    ['<svg><style></svg><p>After</p><style>p{}</style><p>End</p>', '<p>After</p><p>End</p>'],
    ['<math><title></math><p>After</p><title>x</title>', '<p>After</p>'],
    ['Hel<!-- x -->lo', 'Hello'],
    ['<b>Hel<!-- x --><!-- y --></b><?z?>lo<meta name="a"> there', '<b>Hel</b>lo there'],
    ['<table><!-- x --><tr><!-- y --><td>a</td></tr></table>', '<table><tr><td>a</td></tr></table>'],
    ['<svg><!-- </svg> <b " --></svg><p>After</p>', '<p>After</p>'],
    ['<!-- <svg> --><style/>a</style><p>After</p>', '<p>After</p>'],
    ['<p>1 < 2 <3 <_ x</p></p <!-- ><p>After</p>', '<p>1 &lt; 2 &lt;3 &lt;_ x</p><p>After</p>'],
]);

// Parser versions disagree on where these elements end, so it must not see them.
it('hands the parser no element whose end depends on its version', function (string $tag) {
    foreach (["<{$tag}>a</{$tag}>", "<{$tag}/>", "<{$tag}>", "<svg><{$tag}/></svg>", "<svg><{$tag}></svg>", "<svg><{$tag}>a</{$tag}></svg>", "<!--<svg>--><{$tag} />"] as $html) {
        expect(preg_match("/<{$tag}/i", HtmlSanitizer::limitAttributes($html.'<p>Body</p>')))->toBe(0);
    }
    expect(HtmlSanitizer::sanitize("<svg><{$tag}/></svg><p>Body</p>"))->toBe('<p>Body</p>');
})->with(['script', 'style', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext', 'embed']);

it('reads the body as UTF-8 whatever charset it declares', function (string $meta) {
    expect(HtmlSanitizer::sanitize("<html><head>{$meta}</head><body><p>Hello Grüße</p></body></html>"))->toBe('<p>Hello Grüße</p>')
        ->and(QuotedReply::stripHtml("<html><head>{$meta}</head><body><p>Hello Grüße</p><div class=\"gmail_quote\">old</div></body></html>"))->toBe('<p>Hello Grüße</p>');
})->with([
    '<meta charset="UTF-16LE">',
    '<META CHARSET=utf-7 />',
    '<meta content="text/html; charset=UTF-16BE" http-equiv="Content-Type">',
    '<meta http-equiv=content-type content=\'text/html;charset=UCS-4\'>',
]);

it('leaves no tag with more attributes than the limit', function (string $before) {
    $limited = HtmlSanitizer::limitAttributes($before.manyAttributes());
    $document = new DOMDocument;
    @$document->loadHTML('<div>'.$limited.'</div>');

    foreach ($document->getElementsByTagName('*') as $element) {
        expect($element->attributes->length)->toBeLessThanOrEqual(50);
    }
})->with([
    '', '<!-->', '<!--->', '<!-- --!>', '<!-- <!-- -->', '<!-- ', '<!', '<!x>', '<![CDATA[ ', '<![CDATA[>', '<?x>', '<?x ',
    '<style>', '<style/>', '<style></style >', '<script><!-- </script>', '<title>', '<title/>', '<textarea>', '<textarea></textarea x>',
    '<xmp>', '<iframe/>', '<noembed>', '<noframes>', '<plaintext>', '<svg><style/>', '<svg><style>', '<svg><title/>', '<math><script/>',
    '<', '</', '</p ', '</p "', '</3', '<_x ', '<:x ', '<.x ', '<b "', '<b x=\'',
]);

it('reads attributes however they are quoted', function () {
    expect(HtmlSanitizer::sanitize("<img src='https://example.com/a?b=1&amp;c=2'alt=Logo width = 10><br/><a title='say \"hi\" > <b>' href=https://example.com/>x</a>"))
        ->toBe('<img width="10" src="https://example.com/a?b=1&amp;c=2" alt="Logo"><br><a title="say &quot;hi&quot; &gt; &lt;b&gt;" href="https://example.com/">x</a>');
});

it('gives the same result when run twice', function () {
    $once = HtmlSanitizer::sanitize('<div><p>a<div>b</div>&lt;img src=x&gt;<table><td>c</table><b><i>d</b></i>');

    expect(HtmlSanitizer::sanitize($once))->toBe($once)->and($once)->toContain('&lt;img src=x&gt;');
});

it('keeps text whatever charset the message declares', function () {
    $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1"></head><body><p>Grüße 日本</p></body></html>';

    expect(HtmlSanitizer::sanitize($html))->toBe('<p>Grüße 日本</p>');
});

/** One tag with 40,000 different attributes. */
function manyAttributes(): string
{
    return '<p '.implode(' ', array_map(fn ($i) => "a{$i}=1", range(1, 40000))).'>x</p>';
}

it('cuts quoted history from a very long body in linear time', function () {
    $start = microtime(true);
    $kept = QuotedReply::stripHtml(manyAttributes().'<div class="gmail_quote">old</div>');

    expect(microtime(true) - $start)->toBeLessThan(5.0)->and(strip_tags($kept))->toBe('x');
});

it('handles a very long body in linear time', function (string $html) {
    $start = microtime(true);
    $result = HtmlSanitizer::sanitize($html);

    expect(microtime(true) - $start)->toBeLessThan(5.0)->and($result)->toBeString();
})->with([
    fn () => 'href='.str_repeat(' ', 500000).'x javascript : data:',
    fn () => '<p style="'.str_repeat('color:red;', 50000).'">x</p>',
    fn () => str_repeat('<b>', 20000).'x',
    fn () => str_repeat('<div>', 20000).'x',
    fn () => str_repeat('<p>a</p>', 20000),
    fn () => str_repeat('<', 100000),
    fn () => '<p '.str_repeat('a', 100000),
    fn () => '<p a="'.str_repeat('<p a="', 50000),
    fn () => manyAttributes(),
    fn () => str_repeat('<svg/>', 50000),
    fn () => str_repeat('<!--', 100000),
    fn () => str_repeat('<!--a-->', 50000),
    fn () => str_repeat('<![CDATA[>', 50000),
    fn () => str_repeat('<svg><style><title>', 20000),
    fn () => str_repeat('<style>a</style>', 30000),
    fn () => '<svg>'.str_repeat('<style>', 60000).'</svg>',
    fn () => str_repeat('<svg><style></svg>', 20000).'</style>',
    fn () => '<svg>'.str_repeat('<title><style><xmp>', 20000).'</svg></title></style></xmp>',
    fn () => str_repeat('</style', 60000),
    fn () => '<textarea>'.str_repeat('<', 300000),
    fn () => '<_ '.implode(' ', array_map(fn ($i) => "a{$i}=1", range(1, 40000))).'>',
    fn () => '<!-->'.manyAttributes(),
    fn () => '<svg '.str_repeat('=', 100000).'/>',
]);

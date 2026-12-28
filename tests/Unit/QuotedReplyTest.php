<?php

use Escalated\Laravel\Mail\QuotedReply;

function replyFixture(string $name): string
{
    return file_get_contents(dirname(__DIR__).'/Fixtures/email-replies/'.$name);
}

it('keeps only the new text of a plain-text reply', function (string $fixture, string $expected) {
    expect(QuotedReply::stripText(replyFixture($fixture)))->toBe($expected);
})->with([
    'Gmail, attribution wrapped over two lines' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"],
    'Apple Mail on iOS, quoted attribution' => ['apple-ios.txt', "Thanks, that fixed it.\n\nSent from my iPhone"],
    'Apple Mail on macOS' => ['apple-macos.txt', "Will do, I'll send the label today."],
    'Outlook, From/Sent block under a rule' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"],
    'Outlook, Original Message line' => ['outlook-original-message.txt', 'Approved, go ahead with the refund.'],
]);

it('cuts at the marker line alone', function () {
    expect(QuotedReply::stripText("Sounds good.\n\n##- Reply above this line -##\nOld text"))->toBe('Sounds good.')
        ->and(QuotedReply::stripText("Ja.\n> ##- Oberhalb dieser Zeile antworten -##\n> Alt"))->toBe('Ja.');
});

it('leaves a body without quoted history unchanged', function () {
    $body = "Line one\n\nOn second thought, keep it open.\nThanks";

    expect(QuotedReply::stripText($body))->toBe($body);
});

it('keeps the whole body when nothing is above the quote, unless told not to', function () {
    $body = "On Tue, Dec 9, 2026 at 10:15 AM Acme <a@b.c> wrote:\n> old\n\nMy answer below the quote.";

    expect(QuotedReply::stripText($body))->toBe($body)
        ->and(QuotedReply::stripText($body, keepWholeIfEmpty: false))->toBe('');
});

it('reads the text on each side of something removed from the HTML apart', function (string $removed) {
    $marker = '##- Reply above this line -##';

    expect(QuotedReply::stripHtml("<div>Thanks!{$removed}\n{$marker}\nOld message</div>", keepWholeIfEmpty: false))->toBe('<div>Thanks!</div>')
        ->and(QuotedReply::stripHtml("<div>Thanks!{$removed}{$marker}\nOld message</div>", keepWholeIfEmpty: false))->toBe('<div>Thanks!</div>')
        ->and(QuotedReply::stripHtml("<div>Tha{$removed}nks!<p>{$marker}</p></div>"))->toBe('<div>Thanks!<p></p></div>');
})->with(['<!--signature-->', '<![endif]>', '<?x?>', '<meta name="a">', '<style>p{}</style>', '<svg/>']);

it('keeps the formatting above the cut in an HTML reply', function (string $fixture, array $kept, array $removed) {
    $html = QuotedReply::stripHtml(replyFixture($fixture));

    foreach ($kept as $fragment) {
        expect($html)->toContain($fragment);
    }
    foreach ($removed as $fragment) {
        expect($html)->not->toContain($fragment);
    }
})->with([
    'Gmail' => ['gmail.html', ['<b>Can you try again</b>', 'Dana'], ['gmail_quote', 'wrote:', 'Reply above this line', 'still smoking']],
    'Outlook' => ['outlook.html', ['<i>Monday</i>', 'Dana'], ['From:', 'divRplyFwdMsg', 'Reply above this line', 'ESC-00042']],
    'Apple Mail' => ['apple.html', ['<u>fixed</u>', 'Sent from my iPhone'], ['wrote:', 'blockquote', 'Reply above this line']],
]);

<?php

use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Mail\MarkdownText;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Notifications\MentionNotification;
use Escalated\Laravel\Notifications\NewTicketNotification;
use Escalated\Laravel\Notifications\SlaBreachNotification;
use Escalated\Laravel\Notifications\TicketAssignedNotification;
use Escalated\Laravel\Notifications\TicketEscalatedNotification;
use Escalated\Laravel\Notifications\TicketReplyNotification;
use Escalated\Laravel\Notifications\TicketResolvedNotification;
use Escalated\Laravel\Notifications\TicketStatusChangedNotification;
use Escalated\Laravel\Notifications\WorkflowNotification;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;

const MARKDOWN_SUBJECT = 'Hi [open](https://link.test/a) ![p](https://link.test/p.png) **b** <i>x</i>';
const MARKDOWN_BODY = "First [line](https://link.test/a)\n# Second & \"third\"\n\n- a_b_c\n    indented `code`\n| a | b |\n|---|---|\n| 1 | 2 |\n1. last <https://link.test/b>";

/** @return array{html: string, text: string} */
function renderedMail(MailMessage $mail): array
{
    $markdown = app(Markdown::class);
    $view = $mail->markdown ?? 'notifications::email';

    return [
        'html' => (string) $markdown->render($view, $mail->data()),
        'text' => (string) $markdown->renderText($view, $mail->data()),
    ];
}

dataset('notifications with user text', [
    'new ticket' => fn ($ticket, $reply) => new NewTicketNotification($ticket),
    'reply' => fn ($ticket, $reply) => new TicketReplyNotification($reply),
    'assigned' => fn ($ticket, $reply) => new TicketAssignedNotification($ticket),
    'escalated' => fn ($ticket, $reply) => new TicketEscalatedNotification($ticket, MARKDOWN_SUBJECT),
    'resolved' => fn ($ticket, $reply) => new TicketResolvedNotification($ticket),
    'status changed' => fn ($ticket, $reply) => new TicketStatusChangedNotification($ticket, TicketStatus::Open, TicketStatus::Resolved),
    'sla breach' => fn ($ticket, $reply) => new SlaBreachNotification($ticket, 'first_response'),
    'mention' => fn ($ticket, $reply) => new MentionNotification($reply),
    'workflow' => fn ($ticket, $reply) => new WorkflowNotification($ticket, 'Flow', MARKDOWN_BODY),
]);

it('shows user text literally in both parts of every notification', function (Closure $make) {
    $ticket = Ticket::factory()->create(['subject' => MARKDOWN_SUBJECT, 'description' => MARKDOWN_BODY]);
    $reply = Reply::create(['ticket_id' => $ticket->id, 'body' => MARKDOWN_BODY, 'is_internal_note' => false]);

    ['html' => $html, 'text' => $text] = renderedMail($make($ticket, $reply)->toMail($this->createTestUser()));

    expect($html)->not->toContain('href="https://link.test')
        ->not->toContain('src="https://link.test')
        ->not->toContain('<code')
        ->not->toContain('<li')
        ->and(html_entity_decode(strip_tags($html)))->toContain(MARKDOWN_SUBJECT)
        ->and($text)->toContain(MARKDOWN_SUBJECT)
        ->not->toContain('\\[')
        ->not->toContain('&#');
})->with('notifications with user text');

it('keeps the line breaks of a message body', function () {
    $ticket = Ticket::factory()->create(['subject' => 'S', 'description' => MARKDOWN_BODY]);

    ['html' => $html, 'text' => $text] = renderedMail((new NewTicketNotification($ticket))->toMail($this->createTestUser()));

    expect(preg_replace('/ +$/m', '', $text))->toContain(MARKDOWN_BODY)
        ->and($html)->toMatch('/\(https:\/\/link\.test\/a\)<br ?\/?>\s*# Second/');
});

it('returns text without punctuation unchanged', function () {
    expect(MarkdownText::inline('Call them back'))->toBe('Call them back')
        ->and(MarkdownText::block('Call them back'))->toBe('Call them back')
        ->and(MarkdownText::inline(null))->toBe('');
});

it('puts a single-line field on one line', function () {
    expect((string) MarkdownText::inline("a\n\n# b"))->toBe('a &#35; b');
});

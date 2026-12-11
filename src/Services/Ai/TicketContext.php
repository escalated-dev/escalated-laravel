<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\TicketReads;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The ticket text an AI assist prompt carries (docs/ai-assist.md).
 *
 * Subject, status, priority, department, requester name (email only when the
 * admin allows it), the public conversation oldest first, internal notes only
 * when the admin allows them, and for suggest-reply up to three matching
 * published knowledge-base articles. The oldest messages are dropped first to
 * stay under `escalated.ai.max_context_characters`.
 */
class TicketContext
{
    public const MAX_ARTICLES = 3;

    public const ARTICLE_CHARACTERS = 1500;

    public function __construct(protected AiSettings $settings) {}

    public function build(Ticket $ticket, bool $withKnowledgeBase = false): string
    {
        $limit = max(2000, (int) config('escalated.ai.max_context_characters', 24000));

        $header = $this->header($ticket);
        $articles = $withKnowledgeBase ? $this->articles($ticket) : '';
        $budget = $limit - mb_strlen($header) - mb_strlen($articles);

        $messages = $this->messages($ticket);
        $dropped = 0;

        // Drop the oldest messages until the rest fit; the newest one always
        // stays, cut down if it alone is too long.
        while (count($messages) > 1 && $this->length($messages) > $budget) {
            array_shift($messages);
            $dropped++;
        }
        if ($messages !== [] && $this->length($messages) > $budget) {
            $messages[0] = Str::limit($messages[0], max(500, $budget), ' [cut]');
        }

        $conversation = "Conversation, oldest first:\n";
        if ($dropped > 0) {
            $conversation .= "({$dropped} earlier message(s) left out for length.)\n";
        }
        $conversation .= $messages === [] ? "(no messages)\n" : implode("\n", $messages);

        return trim($header."\n".$conversation.($articles !== '' ? "\n".$articles : ''));
    }

    protected function header(Ticket $ticket): string
    {
        $lines = [
            'Subject: '.self::plain((string) $ticket->subject),
            'Status: '.self::value($ticket->status),
            'Priority: '.self::value($ticket->priority),
            'Department: '.($ticket->department?->name ?? 'none'),
            'Customer: '.self::plain((string) $ticket->requester_name),
        ];
        if ($this->settings->get('ai_include_customer_email') && $ticket->requester_email !== '') {
            $lines[] = 'Customer email: '.$ticket->requester_email;
        }

        return implode("\n", $lines)."\n";
    }

    /** @return list<string> */
    protected function messages(Ticket $ticket): array
    {
        $entries = [];

        if (trim((string) $ticket->description) !== '') {
            $entries[] = [$ticket->created_at, 'Customer ('.self::plain($ticket->requester_name).')', (string) $ticket->description];
        }

        $notes = $this->settings->get('ai_include_internal_notes');
        $replies = $ticket->replies()
            ->with('author')
            ->when(! $notes, fn ($query) => $query->where('is_internal_note', false))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($replies as $reply) {
            $entries[] = [$reply->created_at, $this->author($ticket, $reply), (string) $reply->body];
        }

        return array_values(array_filter(array_map(function (array $entry) {
            [$at, $who, $body] = $entry;
            $text = self::plain($body);
            if ($text === '') {
                return null;
            }
            $when = $at instanceof Carbon ? $at->format('Y-m-d H:i') : '';

            return "[{$when}] {$who}:\n{$text}\n";
        }, $entries)));
    }

    protected function author(Ticket $ticket, Reply $reply): string
    {
        $customer = TicketReads::isCustomerSide($reply);
        $name = $reply->author
            ? Escalated::userDisplayName($reply->author, $customer ? $ticket->requester_name : 'Agent')
            : ($customer ? $ticket->requester_name : 'System');

        if ($reply->is_internal_note) {
            return 'Internal note by agent ('.self::plain((string) $name).'), not visible to the customer';
        }

        return ($customer ? 'Customer' : 'Agent').' ('.self::plain((string) $name).')';
    }

    protected function articles(Ticket $ticket): string
    {
        if (! $this->settings->get('ai_knowledge_base') || ! EscalatedSettings::knowledgeBaseEnabled()) {
            return '';
        }

        $words = collect(preg_split('/[^\pL\pN]+/u', mb_strtolower((string) $ticket->subject)) ?: [])
            ->filter(fn ($word) => mb_strlen($word) >= 4)
            ->unique()
            ->sortByDesc(fn ($word) => mb_strlen($word))
            ->take(5)
            ->values();

        if ($words->isEmpty()) {
            return '';
        }

        $articles = Article::published()
            ->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    $query->orWhere(fn ($inner) => $inner->search($word));
                }
            })
            ->orderByTitleMatch($words->first())
            ->latest('updated_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ARTICLES)
            ->get();

        if ($articles->isEmpty()) {
            return '';
        }

        $text = "Knowledge base articles that may help:\n";
        foreach ($articles as $article) {
            $text .= "\nTitle: ".self::plain((string) $article->title)."\n";
            if (Route::has('escalated.customer.kb.show')) {
                $text .= 'Link: '.route('escalated.customer.kb.show', $article->slug)."\n";
            }
            $text .= Str::limit(self::plain((string) $article->body), self::ARTICLE_CHARACTERS, ' [cut]')."\n";
        }

        return $text;
    }

    /** @param list<string> $messages */
    private function length(array $messages): int
    {
        return array_sum(array_map('mb_strlen', $messages)) + count($messages);
    }

    /**
     * HTML to plain text: block ends become line breaks, tags go, entities
     * are decoded, runs of blank lines collapse.
     */
    public static function plain(string $html): string
    {
        $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/\s*(p|div|li|h[1-6]|blockquote|tr)\s*>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */u", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function value(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        return str_replace('_', ' ', (string) ($value ?? 'none'));
    }
}

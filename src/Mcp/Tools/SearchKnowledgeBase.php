<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Mcp\ToolException;
use Escalated\Laravel\Models\Article;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** Published articles, found the way the agent panel's knowledge search finds them. */
class SearchKnowledgeBase extends McpTool
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public function name(): string
    {
        return 'search_knowledge_base';
    }

    public function title(): string
    {
        return 'Search the knowledge base';
    }

    public function description(): string
    {
        return 'Search published knowledge base articles. Returns each match\'s title, public URL (when the help center is public) and a short excerpt.';
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'minLength' => 2, 'description' => 'Words to search for.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many articles to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    protected function required(): array
    {
        return ['query'];
    }

    public function rules(): array
    {
        return [
            'query' => ['required', 'string', 'min:2', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function permissionsFor(array $arguments): array
    {
        return ['kb.view'];
    }

    public function handle(array $arguments, mixed $user): array
    {
        if (! EscalatedSettings::knowledgeBaseEnabled()) {
            throw new ToolException('The knowledge base is turned off on this help desk.');
        }

        $articles = Article::published()
            ->search($arguments['query'])
            ->orderByTitleMatch($arguments['query'])
            ->latest('updated_at')
            ->orderByDesc('id')
            ->limit((int) ($arguments['limit'] ?? self::DEFAULT_LIMIT))
            ->get();

        $linkable = Route::has('escalated.customer.kb.show');

        $results = $articles->map(fn (Article $article) => [
            'id' => $article->id,
            'title' => $article->title,
            'url' => $linkable ? route('escalated.customer.kb.show', $article->slug) : null,
            'excerpt' => Str::limit(preg_replace('/\s+/u', ' ', TicketPresenter::text((string) $article->body)) ?? '', 300),
        ])->values()->all();

        return ['articles' => $results, 'count' => count($results)];
    }
}

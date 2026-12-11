<?php

namespace Escalated\Laravel\Mcp\Tools;

use Escalated\Laravel\Mcp\McpTool;
use Escalated\Laravel\Mcp\TicketPresenter;
use Escalated\Laravel\Models\CannedResponse;

/** The canned responses the agent may use: shared ones and their own. */
class ListCannedResponses extends McpTool
{
    public const LIMIT = 50;

    public function name(): string
    {
        return 'list_canned_responses';
    }

    public function title(): string
    {
        return 'List canned responses';
    }

    public function description(): string
    {
        return 'List the saved replies (canned responses) you can use, optionally matching a search term in the title or text. At most '.self::LIMIT.' are returned.';
    }

    protected function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Words to match in the title or text.'],
        ];
    }

    public function rules(): array
    {
        return ['search' => ['sometimes', 'string', 'max:200']];
    }

    public function handle(array $arguments, mixed $user): array
    {
        $search = trim((string) ($arguments['search'] ?? ''));

        $responses = CannedResponse::forAgent($user->getKey())
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('title', 'like', '%'.$search.'%')
                ->orWhere('body', 'like', '%'.$search.'%')))
            ->orderBy('title')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        $results = $responses->map(fn (CannedResponse $response) => [
            'id' => $response->id,
            'title' => $response->title,
            'body' => TicketPresenter::text((string) $response->body),
        ])->values()->all();

        return ['canned_responses' => $results, 'count' => count($results)];
    }
}

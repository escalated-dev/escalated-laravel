<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Cache\NullStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class Article extends Model
{
    use UsesEscalatedConnection;

    private const VOTE_MEMORY_DAYS = 365;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'view_count' => 'integer',
            'helpful_count' => 'integer',
            'not_helpful_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('articles');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ArticleCategory::class, 'category_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Escalated::userModel(), 'author_id');
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    /**
     * Title or body contains the term, ignoring case on every database
     * (PostgreSQL's LIKE is case-sensitive). `%` and `_` in the term are literal:
     * the pattern escapes them with `!`, which every supported database
     * accepts as an ESCAPE character.
     */
    public function scopeSearch($query, string $term)
    {
        $pattern = self::likePattern($term);
        $grammar = $query->getQuery()->getGrammar();

        return $query->where(function ($q) use ($pattern, $grammar) {
            $q->whereRaw('LOWER('.$grammar->wrap('title').") LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw('LOWER('.$grammar->wrap('body').") LIKE ? ESCAPE '!'", [$pattern]);
        });
    }

    /** Articles whose title contains the term first. */
    public function scopeOrderByTitleMatch($query, string $term)
    {
        $column = $query->getQuery()->getGrammar()->wrap('title');

        return $query->orderByRaw("CASE WHEN LOWER({$column}) LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [self::likePattern($term)]);
    }

    private static function likePattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
    }

    public function incrementViews(): void
    {
        $this->increment('view_count');
    }

    /**
     * Count a reader's helpful / not helpful vote. A voter (a user or a
     * client address) counts once per article for as long as the cache
     * remembers them, up to VOTE_MEMORY_DAYS; later votes are ignored.
     */
    public function recordVote(bool $helpful, string $voter): void
    {
        // Article ids repeat between databases. One hash keeps the key short
        // enough for every cache store.
        $connection = $this->getConnection();
        // Of several write hosts the open connection names only the one it picked.
        $write = config('database.connections.'.$connection->getName().'.write');
        $host = isset($write[0]) ? array_column($write, 'host') : $connection->getConfig('host');
        $key = app(TenantContext::class)->cacheKey('escalated.article-vote.'.hash('sha256', serialize([
            $connection->getName(), $host, $connection->getDatabaseName(),
            $connection->getTablePrefix().$this->getTable(), $this->getKey(), $voter,
        ])));

        // Cache::add() is atomic: only the first vote gets through. The null
        // store keeps nothing and always answers false; count every vote then.
        if (Cache::add($key, true, now()->addDays(self::VOTE_MEMORY_DAYS)) || Cache::getStore() instanceof NullStore) {
            try {
                // One transaction with the model's listeners, so a vote is
                // forgotten only when it was not saved.
                $counted = $connection->transaction(
                    fn () => $this->increment($helpful ? 'helpful_count' : 'not_helpful_count') !== false,
                );
            } finally {
                if (! ($counted ?? false)) {
                    Cache::forget($key); // Not counted, so the reader may try again.
                }
            }
        }
    }

    public function markHelpful(): void
    {
        $this->increment('helpful_count');
    }

    public function markNotHelpful(): void
    {
        $this->increment('not_helpful_count');
    }
}

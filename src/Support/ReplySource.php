<?php

namespace Escalated\Laravel\Support;

/**
 * Records where a reply or note came from (metadata.source, as Slack replies
 * already do) without changing the driver contract that creates it.
 *
 * ReplySource::tag('mcp', fn () => $service->addNote(...)) stamps the first
 * reply created inside the callback, before it is inserted, so the
 * ReplyCreated / InternalNoteAdded listeners already see it. Replies a
 * listener creates in reaction (a workflow's note, say) are not stamped.
 */
final class ReplySource
{
    private static ?string $next = null;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function tag(string $source, callable $callback): mixed
    {
        $previous = self::$next;
        self::$next = $source;

        try {
            return $callback();
        } finally {
            self::$next = $previous;
        }
    }

    /** The pending source, once: the next reply created takes it. */
    public static function take(): ?string
    {
        $source = self::$next;
        self::$next = null;

        return $source;
    }
}

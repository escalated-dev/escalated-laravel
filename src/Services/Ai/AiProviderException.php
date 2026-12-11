<?php

namespace Escalated\Laravel\Services\Ai;

use RuntimeException;

/**
 * A provider call failed. The message is safe to show an agent or admin: it
 * is the provider's own error text (trimmed), or a plain description of a
 * timeout or unreadable answer. It never contains the API key.
 */
class AiProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}

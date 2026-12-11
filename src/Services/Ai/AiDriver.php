<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Models\AiConnection;

/**
 * A provider wire format. Drivers use the framework HTTP client only, so a
 * test fakes them with Http::fake().
 */
interface AiDriver
{
    /**
     * One completion: a system prompt and one user message, no tools.
     *
     * @throws AiProviderException
     */
    public function complete(AiConnection $connection, string $system, string $user, int $maxTokens, float $temperature): AiResult;

    /**
     * Model IDs the provider lists, sorted.
     *
     * @return list<string>
     *
     * @throws AiProviderException
     */
    public function models(AiConnection $connection): array;
}

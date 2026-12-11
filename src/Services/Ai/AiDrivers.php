<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Models\AiConnection;
use InvalidArgumentException;

/** Resolves a connection's driver name to its implementation. */
class AiDrivers
{
    public function for(AiConnection $connection): AiDriver
    {
        return match ($connection->driver) {
            AiConnection::DRIVER_OPENAI_COMPATIBLE => app(OpenAiCompatibleDriver::class),
            AiConnection::DRIVER_ANTHROPIC => app(AnthropicDriver::class),
            default => throw new InvalidArgumentException("Unknown AI driver [{$connection->driver}]."),
        };
    }
}

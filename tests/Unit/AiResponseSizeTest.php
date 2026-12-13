<?php

use Escalated\Laravel\Models\AiConnection;
use Escalated\Laravel\Services\Ai\AiProviderException;
use Escalated\Laravel\Services\Ai\OpenAiCompatibleDriver;
use Psr\Http\Message\StreamInterface;

it('bounds the response sink used for provider requests', function () {
    $driver = new class extends OpenAiCompatibleDriver
    {
        protected const MAX_RESPONSE_BYTES = 2;

        public function responseSink(): ?StreamInterface
        {
            $connection = new AiConnection(['base_url' => 'https://provider.example']);

            return $this->http($connection)->getOptions()['sink'] ?? null;
        }
    };
    $sink = $driver->responseSink();
    expect($sink)->toBeInstanceOf(StreamInterface::class);
    expect($sink->write('ok'))->toBe(2);
    expect(fn () => $sink->write('x'))->toThrow(AiProviderException::class);
});

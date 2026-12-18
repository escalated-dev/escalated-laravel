<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Models\AiConnection;

/**
 * Anthropic's native Messages API (https://api.anthropic.com, version
 * 2023-06-01). A base URL with or without the trailing /v1 both work.
 */
class AnthropicDriver extends HttpDriver
{
    public const VERSION = '2023-06-01';

    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';

    public function complete(AiConnection $connection, string $system, string $user, int $maxTokens, float $temperature): AiResult
    {
        $url = $this->url($connection, 'messages');
        $withTemperature = ! $this->temperatureUnsupported($connection);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $body = [
                'model' => $connection->model,
                'max_tokens' => $maxTokens,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ];
            if ($withTemperature) {
                $body['temperature'] = $temperature;
            }

            $response = $this->send($connection, 'POST', $url, $body);

            if ($response->successful()) {
                return $this->result($connection, $response->json());
            }

            if ($withTemperature && $this->refusesTemperature($response)) {
                $withTemperature = false;
                $this->rememberTemperatureUnsupported($connection);

                continue;
            }

            throw $this->failure($connection, $response);
        }

        throw $this->failure($connection, $response);
    }

    public function models(AiConnection $connection): array
    {
        $response = $this->send($connection, 'GET', $this->url($connection, 'models').'?limit=1000');

        if (! $response->successful()) {
            throw $this->failure($connection, $response);
        }

        return $this->modelIds($response->json('data'));
    }

    protected function headers(AiConnection $connection): array
    {
        $headers = ['anthropic-version' => self::VERSION];
        $key = (string) $connection->api_key;

        if ($key !== '') {
            $headers['x-api-key'] = $key;
        }

        return $headers;
    }

    private function result(AiConnection $connection, mixed $json): AiResult
    {
        // Thinking blocks and any other non-text blocks are skipped.
        $text = trim(collect(data_get($json, 'content', []))
            ->filter(fn ($block) => is_array($block) && ($block['type'] ?? null) === 'text')
            ->map(fn ($block) => (string) ($block['text'] ?? ''))
            ->implode(''));

        if ($text === '') {
            throw new AiProviderException(data_get($json, 'stop_reason') === 'refusal'
                ? 'The model declined to answer this request.'
                : (data_get($json, 'stop_reason') === 'max_tokens'
                    ? 'The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.'
                    : 'The provider returned an empty answer.'));
        }

        return new AiResult(
            $text,
            is_numeric(data_get($json, 'usage.input_tokens')) ? (int) data_get($json, 'usage.input_tokens') : null,
            is_numeric(data_get($json, 'usage.output_tokens')) ? (int) data_get($json, 'usage.output_tokens') : null,
            is_string(data_get($json, 'model')) ? data_get($json, 'model') : null,
        );
    }

    private function url(AiConnection $connection, string $path): string
    {
        $base = rtrim($connection->base_url ?: self::DEFAULT_BASE_URL, '/');

        return (str_ends_with($base, '/v1') ? $base : $base.'/v1').'/'.$path;
    }
}

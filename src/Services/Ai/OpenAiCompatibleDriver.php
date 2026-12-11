<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Models\AiConnection;

/**
 * The OpenAI Chat Completions wire format at any base URL: OpenAI, OpenRouter,
 * Gemini's OpenAI endpoint, Mistral, Groq, DeepSeek, xAI, Azure OpenAI, and
 * local servers (Ollama, LM Studio) that need no key.
 */
class OpenAiCompatibleDriver extends HttpDriver
{
    public function complete(AiConnection $connection, string $system, string $user, int $maxTokens, float $temperature): AiResult
    {
        $url = $this->url($connection, 'chat/completions');
        $tokensParameter = $this->isOpenAi($connection) ? 'max_completion_tokens' : 'max_tokens';
        $withTemperature = ! $this->temperatureUnsupported($connection);
        $swappedTokens = false;

        // At most one retry for each parameter a model may refuse.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $body = [
                'model' => $connection->model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                $tokensParameter => $maxTokens,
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

            if (! $swappedTokens && $response->status() === 400 && str_contains($response->body(), 'max_completion_tokens')) {
                $tokensParameter = $tokensParameter === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                $swappedTokens = true;

                continue;
            }

            throw $this->failure($connection, $response);
        }

        throw $this->failure($connection, $response);
    }

    public function models(AiConnection $connection): array
    {
        $response = $this->send($connection, 'GET', $this->url($connection, 'models'));

        if (! $response->successful()) {
            throw $this->failure($connection, $response);
        }

        return $this->modelIds($response->json('data') ?? $response->json('models'));
    }

    protected function headers(AiConnection $connection): array
    {
        $headers = [];
        $key = (string) $connection->api_key;

        if ($key !== '') {
            $headers['Authorization'] = 'Bearer '.$key;
            // Azure OpenAI authenticates with api-key instead.
            if (str_contains($this->host($connection), '.openai.azure.com')) {
                $headers['api-key'] = $key;
            }
        }

        // OpenRouter attributes requests to the app that sends them.
        if ($this->host($connection) === 'openrouter.ai') {
            $url = (string) config('app.url');
            if ($url !== '') {
                $headers['HTTP-Referer'] = $url;
            }
            $headers['X-Title'] = (string) (config('escalated.app_name') ?: config('app.name') ?: 'Escalated');
        }

        return $headers;
    }

    private function result(AiConnection $connection, mixed $json): AiResult
    {
        $message = data_get($json, 'choices.0.message');
        $content = data_get($message, 'content');

        if (is_array($content)) {
            $content = collect($content)
                ->map(fn ($part) => is_array($part) ? ($part['text'] ?? '') : (is_string($part) ? $part : ''))
                ->implode('');
        }

        $text = trim((string) $content);

        if ($text === '') {
            $refusal = data_get($message, 'refusal');

            throw new AiProviderException(match (true) {
                is_string($refusal) && $refusal !== '' => $this->clean($connection, 'The model declined: '.$refusal),
                data_get($json, 'choices.0.finish_reason') === 'length' => 'The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.',
                default => 'The provider returned an empty answer.',
            });
        }

        return new AiResult(
            $text,
            $this->int(data_get($json, 'usage.prompt_tokens')),
            $this->int(data_get($json, 'usage.completion_tokens')),
            is_string(data_get($json, 'model')) ? data_get($json, 'model') : null,
        );
    }

    private function url(AiConnection $connection, string $path): string
    {
        return rtrim($connection->base_url, '/').'/'.$path;
    }

    private function host(AiConnection $connection): string
    {
        return strtolower((string) parse_url($connection->base_url, PHP_URL_HOST));
    }

    private function isOpenAi(AiConnection $connection): bool
    {
        return $this->host($connection) === 'api.openai.com';
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}

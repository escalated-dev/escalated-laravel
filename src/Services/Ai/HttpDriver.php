<?php

namespace Escalated\Laravel\Services\Ai;

use Escalated\Laravel\Models\AiConnection;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** The parts both drivers share: the HTTP call, timeouts and error text. */
abstract class HttpDriver implements AiDriver
{
    protected const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /** Headers the driver sends on every request, including authentication. */
    abstract protected function headers(AiConnection $connection): array;

    protected function http(AiConnection $connection): PendingRequest
    {
        $buffer = Utils::streamFor();
        $sink = FnStream::decorate($buffer, [
            'write' => static function (string $chunk) use ($buffer): int {
                if (strlen($chunk) > static::MAX_RESPONSE_BYTES - $buffer->tell()) {
                    throw new AiProviderException('The provider response exceeded the size limit.');
                }

                return $buffer->write($chunk);
            },
        ]);

        return Http::acceptJson()
            ->asJson()
            ->withOptions(['sink' => $sink])
            ->timeout(max(1, (int) config('escalated.ai.timeout', 60)))
            ->connectTimeout(10)
            ->withoutRedirecting()
            ->withHeaders($this->headers($connection));
    }

    /**
     * @throws AiProviderException on a connection failure or timeout
     */
    protected function send(AiConnection $connection, string $method, string $url, array $body = []): Response
    {
        try {
            $request = $this->http($connection);

            return $method === 'GET' ? $request->get($url) : $request->post($url, $body);
        } catch (ConnectionException|RequestException|TransferException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof AiProviderException) {
                    throw $cause;
                }
            }

            $message = str_contains(strtolower($e->getMessage()), 'timed out')
                ? 'The provider did not answer within '.max(1, (int) config('escalated.ai.timeout', 60)).' seconds.'
                : 'Could not connect to the provider: '.$e->getMessage();

            throw new AiProviderException($this->clean($connection, $message));
        }
    }

    /** The provider's own error text, or a plain description of the status. */
    protected function errorMessage(AiConnection $connection, Response $response): string
    {
        $json = $response->json();
        $candidates = [];

        if (is_array($json)) {
            $first = array_is_list($json) && isset($json[0]) && is_array($json[0]) ? $json[0] : $json;
            $candidates = [
                data_get($first, 'error.message'),
                data_get($first, 'error'),
                data_get($first, 'message'),
                data_get($first, 'detail'),
                data_get($first, 'detail.0.msg'),
            ];
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $this->clean($connection, 'The provider answered '.$response->status().': '.trim($candidate));
            }
        }

        return match ($response->status()) {
            401, 403 => 'The provider refused the API key ('.$response->status().').',
            404 => 'The provider answered 404. Check the base URL and the model name.',
            429 => 'The provider is rate limiting this key (429). Try again shortly.',
            default => 'The provider answered '.$response->status().'.',
        };
    }

    /** Shorten provider text and make sure the key can never be echoed back. */
    protected function clean(AiConnection $connection, string $message): string
    {
        $key = (string) $connection->api_key;
        if ($key !== '') {
            $message = str_replace($key, '[api key]', $message);
        }

        return Str::limit(preg_replace('/\s+/u', ' ', $message) ?? $message, 300);
    }

    protected function failure(AiConnection $connection, Response $response): AiProviderException
    {
        return new AiProviderException($this->errorMessage($connection, $response), $response->status());
    }

    /**
     * Some models refuse a `temperature` (reasoning models, the newest Claude
     * models). After one refusal the connection's model is remembered for a
     * day, so later requests skip the parameter instead of failing first.
     */
    protected function temperatureUnsupported(AiConnection $connection): bool
    {
        return (bool) Cache::get($this->temperatureCacheKey($connection), false);
    }

    protected function rememberTemperatureUnsupported(AiConnection $connection): void
    {
        Cache::put($this->temperatureCacheKey($connection), true, now()->addDay());
    }

    protected function refusesTemperature(Response $response): bool
    {
        return $response->status() === 400 && str_contains(strtolower($response->body()), 'temperature');
    }

    private function temperatureCacheKey(AiConnection $connection): string
    {
        return 'escalated-ai:no-temperature:'.sha1($connection->driver.'|'.$connection->base_url.'|'.$connection->model);
    }

    /** @return list<string> */
    protected function modelIds(mixed $data): array
    {
        $ids = collect(is_array($data) ? $data : [])
            ->map(fn ($model) => is_array($model) ? ($model['id'] ?? null) : null)
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return $ids;
    }
}

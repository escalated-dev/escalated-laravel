<?php

namespace Escalated\Laravel\Http\Controllers\Api;

use Escalated\Laravel\Mcp\JsonRpcException;
use Escalated\Laravel\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The MCP endpoint: Streamable HTTP, stateless, one JSON-RPC 2.0 message per
 * POST and one JSON answer (no SSE stream, no session id). GET and DELETE
 * answer 405, as the transport allows for a server that offers neither a
 * server-to-client stream nor sessions.
 *
 * Notifications and client responses are accepted with 202 and no body. A
 * body that is not JSON, not a JSON-RPC 2.0 message, or a batch (the
 * 2025-06-18 transport sends one message per POST) answers 400 with a
 * JSON-RPC error. Method errors (unknown method or tool, bad params) answer
 * 200 with the error in the body, as JSON-RPC does.
 */
class McpController extends Controller
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __invoke(Request $request, McpServer $server): Response|JsonResponse
    {
        if (! $request->isMethod('POST')) {
            return new Response('', 405, ['Allow' => 'POST']);
        }

        try {
            $message = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, new JsonRpcException(JsonRpcException::PARSE_ERROR, 'Parse error: the body is not valid JSON.'), 400);
        }

        if (! is_array($message) || $message === [] || array_is_list($message)) {
            $error = is_array($message) && $message !== []
                ? 'Batch requests are not supported: send one JSON-RPC message per request.'
                : 'Invalid Request: expected a JSON-RPC 2.0 message object.';

            return $this->error(null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, $error), 400);
        }

        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $validId = is_string($id) || is_int($id);

        if (($message['jsonrpc'] ?? null) !== '2.0' || ($hasId && ! $validId)) {
            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: expected "jsonrpc": "2.0" and a string or number id.'), 400);
        }

        $method = $message['method'] ?? null;

        if ($method === null) {
            // A client's response to a server request. This server sends
            // none, so there is nothing to match it to: accept and drop it.
            if ($hasId && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
                return new Response('', 202);
            }

            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: no method.'), 400);
        }

        if (! is_string($method) || $method === '') {
            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: method must be a string.'), 400);
        }

        // A notification (no id): notifications/initialized, cancelled, ...
        if (! $hasId) {
            return new Response('', 202);
        }

        $version = $request->headers->get('MCP-Protocol-Version');
        if ($method !== 'initialize' && $version !== null && ! McpServer::supportsVersion($version)) {
            return $this->error($id, new JsonRpcException(JsonRpcException::INVALID_REQUEST, "Unsupported MCP-Protocol-Version: {$version}.", [
                'supported' => McpServer::PROTOCOL_VERSIONS,
            ]), 400);
        }

        $params = $message['params'] ?? [];
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            return $this->error($id, new JsonRpcException(JsonRpcException::INVALID_PARAMS, 'Invalid params: params must be an object.'));
        }

        try {
            $result = $server->call($method, $params, $request->user());
        } catch (JsonRpcException $e) {
            return $this->error($id, $e);
        } catch (\Throwable $e) {
            report($e);

            return $this->error($id, new JsonRpcException(JsonRpcException::INTERNAL_ERROR, 'Internal error.'));
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, [], self::JSON_FLAGS);
    }

    protected function error(string|int|null $id, JsonRpcException $e, int $status = 200): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => $e->toError()], $status, [], self::JSON_FLAGS);
    }
}

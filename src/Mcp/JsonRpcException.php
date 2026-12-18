<?php

namespace Escalated\Laravel\Mcp;

/**
 * A JSON-RPC 2.0 error answered in place of a result: an unknown method or
 * tool, or params the method cannot use. Tool failures are not this: they are
 * results with isError, so the model can read them and try again.
 */
class JsonRpcException extends \RuntimeException
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    public function __construct(int $code, string $message, public readonly mixed $data = null)
    {
        parent::__construct($message, $code);
    }

    /** @return array{code: int, message: string, data?: mixed} */
    public function toError(): array
    {
        $error = ['code' => $this->getCode(), 'message' => $this->getMessage()];

        if ($this->data !== null) {
            $error['data'] = $this->data;
        }

        return $error;
    }
}

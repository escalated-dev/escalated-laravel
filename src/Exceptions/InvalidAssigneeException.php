<?php

namespace Escalated\Laravel\Exceptions;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The user a ticket was to be assigned to does not exist, is not staff, or
 * cannot see the ticket. A request that gets here answers as a validation
 * error on `agent_id`.
 */
class InvalidAssigneeException extends InvalidArgumentException
{
    /** Refused input, not a fault: nothing to log. */
    public function report(): void {}

    public function render(Request $request): Response
    {
        return app(ExceptionHandler::class)->render(
            $request,
            ValidationException::withMessages(['agent_id' => $this->getMessage()]),
        );
    }
}

<?php

namespace Escalated\Laravel\Http\Controllers\Concerns;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Refused input is kept in the session to fill the form in again. Secrets must
 * not be.
 */
trait KeepsSecretsOutOfSession
{
    /** @param  list<string>  $secrets */
    protected function withoutKeeping(array $secrets, Request $request, Closure $save): mixed
    {
        try {
            return $save();
        } catch (ValidationException $e) {
            foreach ($secrets as $key) {
                $request->query->remove($key);
                $request->offsetUnset($key);
            }

            throw $e;
        }
    }
}

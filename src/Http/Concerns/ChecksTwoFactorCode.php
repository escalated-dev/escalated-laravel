<?php

namespace Escalated\Laravel\Http\Concerns;

use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

trait ChecksTwoFactorCode
{
    /**
     * Use up the `code` or `recovery_code` of a request.
     *
     * @throws ValidationException when it is missing or not valid
     */
    protected function requireTwoFactorCode(Request $request, TwoFactorService $service, TwoFactor $twoFactor): void
    {
        $submitted = $request->only(['code', 'recovery_code']);
        // A failed validation keeps the request's input in the session, and a
        // code typed into the wrong field may still be unused.
        foreach (['code', 'recovery_code'] as $key) {
            $request->query->remove($key);
            $request->offsetUnset($key);
        }

        $validated = Validator::make($submitted, [
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:16'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
        ])->validate();

        $usingRecovery = filled($validated['recovery_code'] ?? null);
        $passed = $usingRecovery
            ? $service->useRecoveryCode($twoFactor, (string) $validated['recovery_code'])
            : $service->verifyAndConsume($twoFactor, (string) $validated['code']);

        if (! $passed) {
            Log::notice('Escalated: two-factor code refused', [
                'user_id' => $twoFactor->user_id, 'ip' => $request->ip(), 'route' => $request->route()?->getName(),
            ]);

            throw ValidationException::withMessages($usingRecovery
                ? ['recovery_code' => 'That recovery code is not valid.']
                : ['code' => 'That code is not valid. If you have just used it, wait for the next one.']);
        }
    }
}

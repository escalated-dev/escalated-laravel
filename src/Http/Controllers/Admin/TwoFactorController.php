<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\TwoFactorService;
use Escalated\Laravel\Support\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class TwoFactorController extends Controller
{
    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $twoFactor = TwoFactor::where('user_id', $user->getKey())->first();

        return $this->renderer->render('Escalated/Admin/Settings/TwoFactor', [
            'enabled' => $twoFactor?->isConfirmed() ?? false,
            'pending' => $twoFactor && ! $twoFactor->isConfirmed(),
            'required' => TwoFactorService::required(),
            'disable_requires_code' => true,
        ]);
    }

    public function setup(Request $request, TwoFactorService $service)
    {
        $user = $request->user();

        if (TwoFactorService::confirmedFor($user)) {
            return back()->with('error', 'Two-factor authentication is already enabled. Disable it first to set it up again.');
        }

        // Remove any existing unconfirmed setup
        TwoFactor::where('user_id', $user->getKey())
            ->whereNull('confirmed_at')
            ->delete();

        $secret = $service->generateSecret();
        $recoveryCodes = $service->generateRecoveryCodes();

        TwoFactor::create([
            'user_id' => $user->getKey(),
            'secret' => $secret,
            'recovery_codes' => $recoveryCodes,
        ]);

        return back()->with('two_factor_setup', [
            'qr_uri' => $service->generateQrUri($secret, $user->email),
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function confirm(Request $request, TwoFactorService $service)
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();
        $twoFactor = TwoFactor::where('user_id', $user->getKey())
            ->whereNull('confirmed_at')
            ->first();

        if (! $twoFactor) {
            return back()->withErrors(['code' => 'No pending two-factor setup found.']);
        }

        if (! $service->verifyAndConsume($twoFactor, (string) $request->code)) {
            return back()->withErrors(['code' => 'Invalid verification code.']);
        }

        $recoveryCodes = $twoFactor->recovery_codes ?? [];
        $twoFactor->update(['confirmed_at' => now()]);

        // The code just entered proves the second factor for this session.
        TwoFactorSession::markPassed($request->session(), $user);

        return back()
            ->with('success', 'Two-factor authentication enabled.')
            ->with('two_factor_confirmed', [
                'recovery_codes' => $recoveryCodes,
            ]);
    }

    /** Turn two-factor off. A confirmed enrolment needs an authenticator or recovery code. */
    public function disable(Request $request, TwoFactorService $service)
    {
        $user = $request->user();
        $twoFactor = TwoFactorService::confirmedFor($user);

        if ($twoFactor) {
            $validated = $request->validate([
                'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:16'],
                'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:64'],
            ]);

            $usingRecovery = filled($validated['recovery_code'] ?? null);
            $passed = $usingRecovery
                ? $service->useRecoveryCode($twoFactor, (string) $validated['recovery_code'])
                : $service->verifyAndConsume($twoFactor, (string) $validated['code']);

            if (! $passed) {
                Log::notice('Escalated: refused to disable two-factor, wrong code', ['user_id' => $user->getKey(), 'ip' => $request->ip()]);

                return back()->withErrors($usingRecovery
                    ? ['recovery_code' => 'That recovery code is not valid.']
                    : ['code' => 'That code is not valid. If you have just used it, wait for the next one.']);
            }

            $twoFactor->delete();
        } else {
            // Only an unfinished setup: it may have been confirmed since the check above.
            TwoFactor::where('user_id', $user->getKey())->whereNull('confirmed_at')->delete();
        }

        return back()->with('success', 'Two-factor authentication disabled.');
    }
}

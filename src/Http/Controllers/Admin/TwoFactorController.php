<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Concerns\ChecksTwoFactorCode;
use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\TwoFactorService;
use Escalated\Laravel\Support\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class TwoFactorController extends Controller
{
    use ChecksTwoFactorCode;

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

        // One transaction, so a code is not used up when the removal fails.
        Escalated::db()->transaction(function () use ($request, $service, $user) {
            // Locked: an unfinished setup may be confirmed at this moment.
            $twoFactor = TwoFactor::where('user_id', $user->getKey())->lockForUpdate()->first();

            if ($twoFactor?->isConfirmed()) {
                $this->requireTwoFactorCode($request, $service, $twoFactor);
            }
            if ($twoFactor && ! $twoFactor->delete()) {
                throw new \RuntimeException('Two-factor authentication could not be disabled.');
            }
        });

        return back()->with('success', 'Two-factor authentication disabled.');
    }
}

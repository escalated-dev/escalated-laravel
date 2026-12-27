<?php

use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\TwoFactorService;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->service = new TwoFactorService;
});

it('generates a base32 secret', function () {
    $secret = $this->service->generateSecret();

    // 32 base32 characters: 160 bits, the RFC 4226 recommendation.
    expect($secret)->toHaveLength(32);
    expect($secret)->toMatch('/^[A-Z2-7]+$/');
});

it('builds an otpauth uri', function () {
    $uri = $this->service->generateQrUri('ABCDEFGHIJKLMNOP', 'admin@example.com');

    expect($uri)->toStartWith('otpauth://totp/');
    expect($uri)->toContain('secret=ABCDEFGHIJKLMNOP');
    expect($uri)->toContain('issuer=');
});

it('generates eight recovery codes', function () {
    $codes = $this->service->generateRecoveryCodes();

    expect($codes)->toHaveCount(8);
    expect($codes[0])->toMatch('/^[A-F0-9]{8}-[A-F0-9]{8}$/');
});

it('uses a code once when two requests loaded the enrolment before either used it', function () {
    $secret = $this->service->generateSecret();
    $id = TwoFactor::create(['user_id' => 1, 'secret' => $secret, 'recovery_codes' => ['AAAA1111-BBBB2222', 'CCCC3333-DDDD4444'], 'confirmed_at' => now()])->id;
    [$first, $second, $third] = [TwoFactor::find($id), TwoFactor::find($id), TwoFactor::find($id)];
    $code = (new Google2FA)->getCurrentOtp($secret);

    expect($this->service->verifyAndConsume($first, $code))->toBeTrue()
        ->and($this->service->verifyAndConsume($second, $code))->toBeFalse()
        ->and($this->service->useRecoveryCode($second, 'AAAA1111-BBBB2222'))->toBeTrue()
        ->and($this->service->useRecoveryCode($third, 'AAAA1111-BBBB2222'))->toBeFalse()
        ->and($this->service->useRecoveryCode($third, 'CCCC3333-DDDD4444'))->toBeTrue()
        ->and(TwoFactor::find($id)->recovery_codes)->toBe([]);
});

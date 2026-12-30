<?php

use Escalated\Laravel\Models\TwoFactor;
use Escalated\Laravel\Services\TwoFactorService;
use Escalated\Laravel\Support\TwoFactorSession;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    // These screens exist only while two-factor is switched on.
    config(['escalated.access.two_factor' => true]);
});

it('shows the two-factor settings page', function () {
    $admin = $this->createAdmin();

    $this->actingAs($admin)
        ->get(route('escalated.admin.two-factor.index'))
        ->assertOk();
});

it('starts two-factor setup and flashes qr data', function () {
    $admin = $this->createAdmin();

    $this->actingAs($admin)
        ->post(route('escalated.admin.two-factor.setup'))
        ->assertRedirect()
        ->assertSessionHas('two_factor_setup');

    $record = TwoFactor::query()->where('user_id', $admin->getKey())->firstOrFail();
    expect($record->secret)->not->toBe('');
    expect($record->recovery_codes)->toHaveCount(8);
});

it('confirms a pending setup and flashes recovery codes after success', function () {
    $admin = $this->createAdmin();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $code = currentTotp($secret, now()->timestamp);
    $recoveryCodes = $service->generateRecoveryCodes();

    $twoFactor = TwoFactor::create([
        'user_id' => $admin->getKey(),
        'secret' => $secret,
        'recovery_codes' => $recoveryCodes,
    ]);

    $this->actingAs($admin)
        ->from(route('escalated.admin.two-factor.index'))
        ->post(route('escalated.admin.two-factor.confirm'), ['code' => $code])
        ->assertRedirect(route('escalated.admin.two-factor.index'))
        ->assertSessionHas('two_factor_confirmed');

    expect($twoFactor->fresh()?->confirmed_at)->not->toBeNull();
});

describe('disabling two-factor', function () {
    beforeEach(function () {
        $this->admin = $this->createAdmin();
        $this->secret = app(TwoFactorService::class)->generateSecret();
        $this->twoFactor = TwoFactor::create([
            'user_id' => $this->admin->getKey(),
            'secret' => $this->secret,
            'recovery_codes' => ['CODE-1', 'CODE-2'],
            'confirmed_at' => now(),
        ]);
        // The session has passed the challenge, which is not enough by itself.
        $this->disable = fn (array $data) => $this->actingAs($this->admin)
            ->withSession([TwoFactorSession::KEY => (string) $this->admin->getKey()])
            ->from(route('escalated.admin.two-factor.index'))
            ->post(route('escalated.admin.two-factor.disable'), $data);
    });

    it('tells the page that a code is needed', function () {
        $this->actingAs($this->admin)
            ->withSession([TwoFactorSession::KEY => (string) $this->admin->getKey()])
            ->get(route('escalated.admin.two-factor.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('enabled', true)->where('disable_requires_code', true));
    });

    it('takes an authenticator code or a recovery code', function (string $field) {
        ($this->disable)([$field => $field === 'code' ? currentTotp($this->secret, now()->timestamp) : 'code-2'])
            ->assertRedirect(route('escalated.admin.two-factor.index'))
            ->assertSessionHasNoErrors();

        expect($this->twoFactor->fresh())->toBeNull();
    })->with(['code', 'recovery_code']);

    it('stays on without a valid code', function (array $data, string $field) {
        ($this->disable)($data)->assertSessionHasErrors($field);

        expect($this->twoFactor->fresh()?->isConfirmed())->toBeTrue()
            ->and($this->twoFactor->fresh()->recovery_codes)->toBe(['CODE-1', 'CODE-2']);
    })->with([
        'nothing' => [[], 'code'],
        'empty code' => [['code' => ''], 'code'],
        'not a number' => [['code' => 'abcdef'], 'code'],
        'wrong recovery code' => [['recovery_code' => 'CODE-3'], 'recovery_code'],
        'a list' => [['code' => ['1']], 'code'],
    ]);

    it('refuses a code that was already used', function () {
        $code = currentTotp($this->secret, now()->timestamp);
        app(TwoFactorService::class)->verifyAndConsume($this->twoFactor, $code);

        ($this->disable)(['code' => $code])->assertSessionHasErrors('code');

        expect($this->twoFactor->fresh())->not->toBeNull();
    });

    it('does not use up the code when the removal fails', function (bool $throws) {
        TwoFactor::deleting(fn () => $throws ? throw new RuntimeException('stopped') : false);

        ($this->disable)(['recovery_code' => 'CODE-1'])->assertStatus(500);

        expect($this->twoFactor->fresh()->recovery_codes)->toBe(['CODE-1', 'CODE-2']);
    })->with(['with an error' => true, 'because an observer refuses it' => false]);

    it('keeps refused codes out of the session', function (string $route, array $data, bool $inQuery) {
        $this->actingAs($this->admin)
            ->withSession($route === 'escalated.admin.two-factor.disable' ? [TwoFactorSession::KEY => (string) $this->admin->getKey()] : [])
            ->post(route($route).($inQuery ? '?'.http_build_query($data) : ''), ($inQuery ? [] : $data) + ['other' => 'kept'])
            ->assertSessionHasErrors(array_key_first($data));

        expect(session('_old_input'))->toBe(['other' => 'kept']);
    })->with(['escalated.admin.two-factor.disable', 'escalated.two-factor.verify'])->with([
        'recovery code in the wrong field' => [['code' => 'AAAA1111-BBBB2222']],
        'wrong recovery code' => [['recovery_code' => 'AAAA1111-BBBB2222']],
    ])->with(['in the body' => false, 'in the query' => true]);

    it('limits the attempts', function () {
        foreach (range(1, 5) as $i) {
            ($this->disable)(['recovery_code' => 'WRONG'])->assertRedirect();
        }

        ($this->disable)(['recovery_code' => 'CODE-1'])->assertTooManyRequests();
        expect($this->twoFactor->fresh())->not->toBeNull();
    });

    it('removes an unfinished setup without a code', function () {
        $this->twoFactor->update(['confirmed_at' => null]);

        ($this->disable)([])->assertSessionHasNoErrors();

        expect($this->twoFactor->fresh())->toBeNull();
    });
});

function currentTotp(string $secret, int $timestamp): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $map = array_flip(str_split($alphabet));
    $binary = '';

    foreach (str_split(strtoupper($secret)) as $char) {
        $binary .= str_pad(decbin($map[$char] ?? 0), 5, '0', STR_PAD_LEFT);
    }

    $decoded = '';
    for ($i = 0; $i + 8 <= strlen($binary); $i += 8) {
        $decoded .= chr(bindec(substr($binary, $i, 8)));
    }

    $timeSlice = (int) floor($timestamp / 30);
    $time = pack('N*', 0, $timeSlice);
    $hmac = hash_hmac('sha1', $time, $decoded, true);
    $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
    $code = (
        ((ord($hmac[$offset]) & 0x7F) << 24) |
        ((ord($hmac[$offset + 1]) & 0xFF) << 16) |
        ((ord($hmac[$offset + 2]) & 0xFF) << 8) |
        (ord($hmac[$offset + 3]) & 0xFF)
    ) % 1000000;

    return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
}

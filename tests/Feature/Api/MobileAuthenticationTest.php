<?php

use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\MobileLoginLimiter;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Escalated\Laravel\Tests\Fixtures\VerifiableTestUser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;

it('registers a customer and returns a mobile token payload', function () {
    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Customer One',
        'email' => 'customer1@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertStatus(201)
        ->assertJsonPath('user.email', 'customer1@example.com')
        ->assertJsonPath('data.user.name', 'Customer One');

    expect(TestUser::where('email', 'customer1@example.com')->exists())->toBeTrue();
});

it('logs a customer in and validates the mobile token', function () {
    $user = TestUser::create([
        'name' => 'Existing Customer',
        'email' => 'existing@example.com',
        'password' => bcrypt('password123'),
    ]);

    $login = $this->postJson('/support/api/v1/mobile/auth/login', [
        'email' => 'existing@example.com',
        'password' => 'password123',
    ])->assertOk()
        ->json();

    $token = $login['token'];

    $this->postJson('/support/api/v1/mobile/auth/validate', [], [
        'Authorization' => 'Bearer '.$token,
    ])->assertOk()
        ->assertJsonPath('data.email', 'existing@example.com');
});

it('refreshes and revokes the previous mobile token', function () {
    $user = TestUser::create([
        'name' => 'Refresh Customer',
        'email' => 'refresh@example.com',
        'password' => bcrypt('password123'),
    ]);

    $result = ApiToken::createToken($user, 'Mobile Login', ['customer']);

    $refresh = $this->postJson('/support/api/v1/mobile/auth/refresh', [], [
        'Authorization' => 'Bearer '.$result['plainTextToken'],
    ])->assertOk()
        ->json();

    $this->postJson('/support/api/v1/mobile/auth/validate', [], [
        'Authorization' => 'Bearer '.$result['plainTextToken'],
    ])->assertStatus(401);

    $this->postJson('/support/api/v1/mobile/auth/validate', [], [
        'Authorization' => 'Bearer '.$refresh['token'],
    ])->assertOk()
        ->assertJsonPath('data.email', 'refresh@example.com');
});

function refreshMobileToken($test, string $plainText): ApiToken
{
    $refresh = $test->postJson('/support/api/v1/mobile/auth/refresh', [], [
        'Authorization' => 'Bearer '.$plainText,
    ])->assertOk()->json();

    return ApiToken::findByPlainText($refresh['token']);
}

function mobileRefreshUser(): TestUser
{
    return TestUser::create([
        'name' => 'Refresh User',
        'email' => 'refresh-'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ]);
}

it('keeps the original expiry when refreshing a token with no configured expiry', function () {
    config(['escalated.api.token_expiry_days' => null]);
    $expiresAt = now()->addDays(10)->startOfSecond();
    $result = ApiToken::createToken(mobileRefreshUser(), 'Staff token', ['*'], $expiresAt);

    $new = refreshMobileToken($this, $result['plainTextToken']);

    expect($new->expires_at)->not->toBeNull()
        ->and($new->expires_at->timestamp)->toBe($expiresAt->timestamp);
});

it('never moves the expiry later than the original token', function () {
    config(['escalated.api.token_expiry_days' => 30]);
    $expiresAt = now()->addDays(5)->startOfSecond();
    $result = ApiToken::createToken(mobileRefreshUser(), 'Mobile Login', ['customer'], $expiresAt);

    $new = refreshMobileToken($this, $result['plainTextToken']);

    expect($new->expires_at->timestamp)->toBe($expiresAt->timestamp);
});

it('uses the configured expiry when it ends before the original token', function () {
    config(['escalated.api.token_expiry_days' => 30]);
    $result = ApiToken::createToken(mobileRefreshUser(), 'Mobile Login', ['customer'], now()->addDays(60));

    $new = refreshMobileToken($this, $result['plainTextToken']);

    expect(abs($new->expires_at->timestamp - now()->addDays(30)->timestamp))->toBeLessThan(5);
});

it('keeps a token without expiry unbounded only when no expiry is configured', function () {
    config(['escalated.api.token_expiry_days' => null]);
    $result = ApiToken::createToken(mobileRefreshUser(), 'Mobile Login', ['customer']);
    expect(refreshMobileToken($this, $result['plainTextToken'])->expires_at)->toBeNull();

    config(['escalated.api.token_expiry_days' => 30]);
    $result = ApiToken::createToken(mobileRefreshUser(), 'Mobile Login', ['customer']);
    $new = refreshMobileToken($this, $result['plainTextToken']);
    expect(abs($new->expires_at->timestamp - now()->addDays(30)->timestamp))->toBeLessThan(5);
});

it('keeps the abilities and name of the refreshed token', function () {
    config(['escalated.api.token_expiry_days' => null]);
    $user = mobileRefreshUser();
    $result = ApiToken::createToken($user, 'Staff token', ['*'], now()->addDays(10));

    $new = refreshMobileToken($this, $result['plainTextToken']);

    expect($new->abilities)->toBe(['*'])
        ->and($new->name)->toBe('Staff token')
        ->and($new->tokenable_id)->toBe($user->getKey());
});

// --- Changing the profile -----------------------------------------------------

function mobileProfileHeaders(TestUser $user): array
{
    return ['Authorization' => 'Bearer '.ApiToken::createToken($user, 'Mobile Login', ['customer'])['plainTextToken']];
}

it('asks for the current password to change the email address', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    $url = '/support/api/v1/mobile/auth/profile';

    $this->putJson($url, ['email' => 'changed@example.com'], $headers)->assertJsonValidationErrors('current_password');
    $this->putJson($url, ['email' => 'changed@example.com', 'current_password' => 'wrong'], $headers)
        ->assertJsonValidationErrors('current_password');
    expect($user->fresh()->email)->toBe($user->email);

    $this->putJson($url, ['email' => 'changed@example.com', 'current_password' => 'password123'], $headers)
        ->assertOk()->assertJsonPath('data.email', 'changed@example.com');
});

it('limits current password attempts on the profile', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    $url = '/support/api/v1/mobile/auth/profile';

    foreach (range(1, 5) as $i) {
        $this->putJson($url, ['email' => 'changed@example.com', 'current_password' => 'wrong'], $headers)->assertUnprocessable();
    }

    $this->putJson($url, ['email' => 'changed@example.com', 'current_password' => 'password123'], $headers)->assertTooManyRequests();
    $this->putJson($url, ['name' => 'Still Works'], $headers)->assertOk();
    expect($user->fresh()->email)->toBe($user->email);
});

it('updates the name, or the same email again, without a password', function () {
    $user = mobileRefreshUser();
    $user->forceFill(['email_verified_at' => now()])->save();

    $this->putJson('/support/api/v1/mobile/auth/profile', ['name' => 'New Name', 'email' => $user->email], mobileProfileHeaders($user))
        ->assertOk()->assertJsonPath('data.name', 'New Name');

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('marks a changed email unverified and sends the verification mail', function () {
    config(['escalated.user_model' => VerifiableTestUser::class]);
    VerifiableTestUser::$sent = 0;
    $user = VerifiableTestUser::create([
        'name' => 'Verified', 'email' => 'verified@example.com', 'password' => bcrypt('password123'), 'email_verified_at' => now(),
    ]);
    $headers = mobileProfileHeaders($user);
    $url = '/support/api/v1/mobile/auth/profile';

    $this->putJson($url, ['name' => 'Renamed'], $headers)->assertOk();
    expect(VerifiableTestUser::$sent)->toBe(0)->and($user->fresh()->hasVerifiedEmail())->toBeTrue();

    $this->putJson($url, ['email' => 'moved@example.com', 'current_password' => 'password123'], $headers)->assertOk();
    expect(VerifiableTestUser::$sent)->toBe(1)->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('fires the Registered event on registration', function () {
    Event::fake([Registered::class]);

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Customer', 'email' => 'registered@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertCreated();

    Event::assertDispatched(Registered::class, fn ($event) => $event->user->email === 'registered@example.com');
});

it('treats an email address as taken whatever its case', function () {
    TestUser::create(['name' => 'Owner', 'email' => 'Owner@Example.com', 'password' => bcrypt('password123')]);
    $user = mobileRefreshUser();

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Other', 'email' => 'owner@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertJsonValidationErrors('email');
    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'OWNER@example.com', 'current_password' => 'password123',
    ], mobileProfileHeaders($user))->assertJsonValidationErrors('email');

    // The case of your own address is yours to change.
    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => strtoupper($user->email), 'current_password' => 'password123',
    ], mobileProfileHeaders($user))->assertOk();
});

// --- Sign-in limits -------------------------------------------------------------

function mobileLogin($test, string $email, string $password, string $ip = '192.0.2.1')
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/support/api/v1/mobile/auth/login', ['email' => $email, 'password' => $password]);
}

it('limits failed sign-ins per email address and IP', function (string $email) {
    TestUser::create(['name' => 'Known', 'email' => 'known@example.com', 'password' => bcrypt('password123')]);

    foreach (range(1, 5) as $i) {
        mobileLogin($this, $i % 2 ? $email : strtoupper($email), 'wrong')->assertUnprocessable();
    }

    mobileLogin($this, $email, 'password123')->assertTooManyRequests()->assertHeader('Retry-After')->assertJsonStructure(['message', 'retry_after']);
    mobileLogin($this, 'someone-else@example.com', 'wrong')->assertUnprocessable();
    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.2')->assertOk();
})->with(['known' => 'known@example.com', 'unknown' => 'unknown@example.com']);

it('does not count successful sign-ins towards the limit', function () {
    TestUser::create(['name' => 'Known', 'email' => 'known@example.com', 'password' => bcrypt('password123')]);

    foreach (range(1, 8) as $i) {
        mobileLogin($this, 'known@example.com', 'password123')->assertOk();
    }
});

it('caps failed sign-ins for one email across addresses but not from an address that signed in before', function () {
    TestUser::create(['name' => 'Known', 'email' => 'known@example.com', 'password' => bcrypt('password123')]);
    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.1')->assertOk();

    $failures = MobileLoginLimiter::EMAIL_FAILURES_PER_HOUR;
    foreach (range(1, $failures) as $i) {
        app(MobileLoginLimiter::class)->failed('known@example.com');
    }

    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.9')->assertTooManyRequests();
    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.1')->assertOk();
});

it('hashes once for an unknown email as it does for a known one', function () {
    Hash::spy();
    Hash::shouldReceive('make')->once()->andReturn('hash');

    mobileLogin($this, 'nobody@example.com', 'password123')->assertUnprocessable()
        ->assertExactJson(['message' => 'Invalid credentials.']);
});

// --- Password reset ---------------------------------------------------------------

it('deletes the user\'s mobile tokens on a password reset and keeps the others', function () {
    $user = mobileRefreshUser();
    $other = mobileRefreshUser();
    ApiToken::createToken($user, 'Mobile Login', ['customer']);
    ApiToken::createToken($user, 'Mobile Registration', ['customer']);
    $kept = [
        ApiToken::createToken($user, 'Extension', ['agent'], null, 'browser_extension')['token']->id,
        ApiToken::createToken($user, 'MCP: Desktop', ['agent'], null, 'mcp')['token']->id,
        ApiToken::createToken($user, 'Staff token', ['*'])['token']->id,
        ApiToken::createToken($other, 'Mobile Login', ['customer'])['token']->id,
    ];

    event(new PasswordReset($user));

    expect(ApiToken::orderBy('id')->pluck('id')->all())->toBe($kept);
});

// --- Request limits -----------------------------------------------------------------

it('limits signed-in requests per token, not per address', function () {
    config(['escalated.api.rate_limit' => 3]);
    $first = mobileProfileHeaders(mobileRefreshUser());
    $second = mobileProfileHeaders(mobileRefreshUser());
    $url = '/support/api/v1/mobile/auth/me';

    foreach (range(1, 3) as $i) {
        $this->getJson($url, $first)->assertOk()->assertHeader('X-RateLimit-Limit', 3);
    }

    $this->getJson($url, $first)->assertTooManyRequests();
    $this->getJson($url, $second)->assertOk();
    $this->getJson('/support/api/v1/mobile/departments')->assertOk();
});

it('limits refused tokens per address without stopping valid ones', function () {
    config(['escalated.api.rate_limit' => 3]);
    $headers = mobileProfileHeaders(mobileRefreshUser());
    $url = '/support/api/v1/mobile/auth/me';

    foreach (range(1, 3) as $i) {
        $this->getJson($url, ['Authorization' => 'Bearer wrong'.$i])->assertUnauthorized();
    }

    $this->getJson($url, ['Authorization' => 'Bearer wrong'])->assertTooManyRequests()->assertHeader('Retry-After');
    $this->getJson($url, $headers)->assertOk();
});

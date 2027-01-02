<?php

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Support\MobileLoginLimiter;
use Escalated\Laravel\Tests\Fixtures\LowercaseEmailTestUser;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Escalated\Laravel\Tests\Fixtures\VerifiableTestUser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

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

it('marks a changed email unverified when the old one is verified during the request', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    // Right after the request has loaded its user.
    $verified = false;
    TestUser::retrieved(function (TestUser $user) use (&$verified) {
        if (! $verified) {
            $verified = DB::table('users')->where('id', $user->getKey())->update(['email_verified_at' => now()]) === 1;
        }
    });

    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertOk();

    expect($verified)->toBeTrue()
        ->and($user->fresh()->email)->toBe('changed@example.com')
        ->and($user->fresh()->email_verified_at)->toBeNull();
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

it('checks the email again when saving, in case another request just took it', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    $taken = null;
    DB::listen(function ($query) use (&$taken) {
        if ($taken !== null && str_contains($query->sql, 'LOWER(email)')) {
            [$email, $taken] = [$taken, null];
            TestUser::create(['name' => 'First', 'email' => $email, 'password' => 'x']);
        }
    });

    $taken = 'New@Example.com';
    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Second', 'email' => 'new@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertJsonValidationErrors('email');

    $taken = 'Moved@Example.com';
    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'moved@example.com', 'current_password' => 'password123',
    ], $headers)->assertJsonValidationErrors('email');

    expect(TestUser::pluck('email')->all())->toEqualCanonicalizing([$user->email, 'New@Example.com', 'Moved@Example.com']);
});

it('does not save an email while another request is saving it in any letter case', function () {
    $lock = Cache::lock('escalated:mobile-email:'.hash('sha256', 'busy@example.com'), 30);
    $lock->get();
    $data = ['name' => 'Busy', 'email' => 'Busy@Example.com', 'password' => 'password123', 'password_confirmation' => 'password123'];

    $this->postJson('/support/api/v1/mobile/auth/register', $data)
        ->assertTooManyRequests()->assertHeader('Retry-After')->assertJsonStructure(['message', 'retry_after']);
    expect(TestUser::count())->toBe(0);

    $lock->release();
    $this->postJson('/support/api/v1/mobile/auth/register', $data)->assertCreated();
});

it('refuses an email change the user model does not accept', function () {
    $user = mobileRefreshUser();
    $user->forceFill(['email_verified_at' => now()])->save();
    $headers = mobileProfileHeaders($user);
    TestUser::retrieved(fn (TestUser $user) => $user->guard(['email']));

    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertJsonValidationErrors('email');
    $this->putJson('/support/api/v1/mobile/auth/profile', ['name' => 'Renamed', 'email' => $user->email], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Renamed');

    expect($user->fresh()->email)->toBe($user->email)
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
});

it('does not treat an email the model stores unchanged as a change', function () {
    config(['escalated.user_model' => LowercaseEmailTestUser::class]);
    $user = LowercaseEmailTestUser::create([
        'name' => 'Lower', 'email' => 'lower@example.com', 'password' => bcrypt('password123'), 'email_verified_at' => now(),
    ]);

    $this->putJson('/support/api/v1/mobile/auth/profile', ['email' => 'Lower@Example.com'], mobileProfileHeaders($user))->assertOk();

    expect($user->fresh()->email_verified_at)->not->toBeNull();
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
        app(MobileLoginLimiter::class)->attempt('known@example.com', "address-{$i}");
    }

    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.9')->assertTooManyRequests();
    mobileLogin($this, 'known@example.com', 'password123', '192.0.2.1')->assertOk();
});

it('counts sign-ins still in progress towards the limit across addresses', function () {
    $limiter = app(MobileLoginLimiter::class);
    foreach (range(1, MobileLoginLimiter::EMAIL_FAILURES_PER_HOUR) as $i) {
        expect($limiter->attempt('known@example.com', "address-{$i}"))->toBeNull();
    }

    expect($limiter->attempt('known@example.com', 'address-new'))->toBeInt();

    // A sign-in that succeeds gives its place back.
    $limiter->succeeded('known@example.com', 'address-1');
    expect($limiter->attempt('known@example.com', 'address-new'))->toBeNull()
        ->and($limiter->attempt('known@example.com', 'address-other'))->toBeInt();
});

it('remembers an address for 30 days from its last sign-in', function () {
    $limiter = app(MobileLoginLimiter::class);
    $signIn = function () use ($limiter) {
        $limiter->attempt('known@example.com', 'home');
        $limiter->succeeded('known@example.com', 'home');
    };
    $signIn();
    $this->travel(29)->days();
    $signIn();
    $this->travel(2)->days();

    foreach (range(1, MobileLoginLimiter::EMAIL_FAILURES_PER_HOUR) as $i) {
        $limiter->attempt('known@example.com', "address-{$i}");
    }

    expect($limiter->attempt('known@example.com', 'elsewhere'))->toBeInt()
        ->and($limiter->attempt('known@example.com', 'home'))->toBeNull();

    $this->travel(29)->days();
    foreach (range(1, MobileLoginLimiter::EMAIL_FAILURES_PER_HOUR) as $i) {
        $limiter->attempt('known@example.com', "address-{$i}");
    }
    expect($limiter->attempt('known@example.com', 'home'))->toBeInt();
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

it('deletes the user\'s mobile tokens when their password changes, and only then', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    $staff = ApiToken::createToken($user, 'Staff token', ['*'])['token']->id;

    $user->update(['name' => 'New name']);
    $this->getJson('/support/api/v1/mobile/auth/me', $headers)->assertOk();

    $user->update(['password' => bcrypt('new-password')]);
    $this->getJson('/support/api/v1/mobile/auth/me', $headers)->assertUnauthorized();
    expect(ApiToken::pluck('id')->all())->toBe([$staff]);
});

it('does not refresh a token deleted by a password reset during the request', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    // The token check records the token's use before the controller runs.
    ApiToken::updated(fn () => event(new PasswordReset($user)));

    $this->postJson('/support/api/v1/mobile/auth/refresh', [], $headers)->assertUnauthorized();

    expect(ApiToken::count())->toBe(0);
});

it('deletes a token that is refreshed while a password reset is deleting it', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    $refreshed = false;
    DB::listen(function ($query) use (&$refreshed, $headers) {
        if (! $refreshed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'abilities')) {
            $refreshed = true;
            $this->postJson('/support/api/v1/mobile/auth/refresh', [], $headers)->assertOk();
        }
    });

    event(new PasswordReset($user));

    expect($refreshed)->toBeTrue()->and(ApiToken::count())->toBe(0);
});

it('does not sign in with a password that is reset during the request', function () {
    $user = mobileRefreshUser();
    ApiToken::creating(function () use ($user) {
        $user->forceFill(['password' => bcrypt('new-password')])->save();
        event(new PasswordReset($user));
    });

    mobileLogin($this, $user->email, 'password123')->assertUnprocessable();

    expect(ApiToken::count())->toBe(0);
});

it('does not sign in after registration when the password is reset by then', function () {
    Event::listen(Registered::class, function (Registered $event) {
        $event->user->forceFill(['password' => bcrypt('new-password')])->save();
        event(new PasswordReset($event->user));
    });

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Customer', 'email' => 'registered@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertUnprocessable()->assertJsonMissingPath('token');

    expect(ApiToken::count())->toBe(0)
        ->and(TestUser::where('email', 'registered@example.com')->exists())->toBeTrue();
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

it('stops logging refused tokens once an address is over the limit', function () {
    config(['escalated.api.rate_limit' => 3]);
    $headers = mobileProfileHeaders(mobileRefreshUser());
    $url = '/support/api/v1/mobile/auth/me';
    Log::spy();

    foreach (range(1, 6) as $i) {
        $this->getJson($url, ['Authorization' => 'Bearer wrong'.$i])->assertStatus($i > 3 ? 429 : 401);
    }

    Log::shouldHaveReceived('warning')->times(3);
    $this->getJson($url, $headers)->assertOk();
});

it('counts tokens refused with 403 but not what a signed-in customer may not see', function () {
    config(['escalated.api.rate_limit' => 3]);
    $user = mobileRefreshUser();
    $ticket = Ticket::factory()->create();
    $headers = mobileProfileHeaders($user);
    $agent = ['Authorization' => 'Bearer '.ApiToken::createToken($user, 'Agent', ['agent'])['plainTextToken']];
    $mcp = ['Authorization' => 'Bearer '.ApiToken::createToken($user, 'MCP', ['*'], null, 'mcp')['plainTextToken']];
    $url = '/support/api/v1/mobile/auth/me';

    foreach (range(1, 3) as $i) {
        $this->getJson('/support/api/v1/mobile/tickets/'.$ticket->reference, $headers)->assertForbidden();
    }

    $this->getJson($url, $agent)->assertForbidden();
    $this->getJson($url, $mcp)->assertForbidden();
    $this->getJson($url, $agent)->assertForbidden();
    $this->getJson($url, $mcp)->assertTooManyRequests();
    $this->getJson($url, $agent)->assertTooManyRequests();
});

it('gives no token at registration when the host replaces the password', function (string $event, string $password) {
    $replace = fn (TestUser $user) => TestUser::withoutEvents(fn () => $user->forceFill(['password' => $password])->save());
    $event === 'created'
        ? TestUser::created($replace)
        : Event::listen(Registered::class, fn (Registered $registered) => $replace($registered->user));

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'New', 'email' => 'new@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertUnprocessable();

    expect(TestUser::where('email', 'new@example.com')->exists())->toBeTrue()
        ->and(ApiToken::count())->toBe(0);
})->with([
    'while saving' => ['created', '$2y$04$abcdefghijklmnopqrstuuW3Q5v1r1z0u0n0m0l0k0j0i0h0g0f0e'],
    'with a marker that is not a hash' => ['registered', 'disabled'],
]);

it('keeps the real verification date visible to observers of an email change', function () {
    $user = $this->createTestUser(['email' => 'old@example.com', 'password' => bcrypt('password123')]);
    $token = ApiToken::createToken($user, 'Mobile Login', ['customer'])['plainTextToken'];
    $seen = [];
    TestUser::updating(function (TestUser $user) use (&$seen) {
        if ($user->isDirty('email')) {
            $seen[] = $user->getOriginal('email_verified_at');
        }
    });
    $change = fn (string $email) => $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => $email, 'current_password' => 'password123',
    ], ['Authorization' => 'Bearer '.$token])->assertOk();

    $change('one@example.com');
    TestUser::whereKey($user->id)->update(['email_verified_at' => '2026-01-02 03:04:05']);
    $change('two@example.com');

    expect($seen[0])->toBeNull()
        ->and((string) $seen[1])->toStartWith('2026-01-02 03:04:05')
        ->and($user->fresh()->email_verified_at)->toBeNull();
});

it('marks a changed email unverified when an observer verifies the old one while it is saved', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    TestUser::updating(fn (TestUser $user) => DB::table('users')->where('id', $user->getKey())->update(['email_verified_at' => now()]));

    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertOk();

    expect($user->fresh()->email)->toBe('changed@example.com')
        ->and($user->fresh()->email_verified_at)->toBeNull();
});

it('keeps a new account verified when the host verifies it on creation', function () {
    TestUser::created(fn (TestUser $user) => $user->forceFill(['email_verified_at' => now()])->save());

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'New', 'email' => 'new@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertCreated();

    expect(TestUser::where('email', 'new@example.com')->firstOrFail()->email_verified_at)->not->toBeNull();
});

it('marks a changed email unverified when the verification date was not loaded', function (bool $reloaded) {
    $user = mobileRefreshUser();
    $user->forceFill(['email_verified_at' => now()])->save();
    $headers = mobileProfileHeaders($user);
    TestUser::addGlobalScope('partial', fn ($query) => $query->select(['id', 'name', 'email', 'password']));
    if ($reloaded) {
        TestUser::updated(fn (TestUser $user) => $user->setRawAttributes((array) DB::table('users')->find($user->getKey())));
    }

    try {
        $this->putJson('/support/api/v1/mobile/auth/profile', [
            'email' => 'changed@example.com', 'current_password' => 'password123',
        ], $headers)->assertOk();
    } finally {
        TestUser::clearBootedModels();
        TestUser::setAllGlobalScopes(array_diff_key(TestUser::getAllGlobalScopes(), [TestUser::class => true]));
    }

    $row = DB::table('users')->find($user->id);
    expect($row->email)->toBe('changed@example.com')->and($row->email_verified_at)->toBeNull();
})->with(['nor later' => false, 'until an observer reloads the user' => true]);

it('refuses an email change when the password is reset after it was checked', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    // The attempts are cleared once the password was right.
    Event::listen(KeyForgotten::class, function (KeyForgotten $event) use ($user) {
        if (str_starts_with($event->key, 'escalated_mobile_password:')) {
            DB::table('users')->where('id', $user->id)->update(['password' => bcrypt('new-password')]);
        }
    });

    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertJsonValidationErrors('current_password');

    expect($user->fresh()->email)->toBe($user->email)
        ->and(Hash::check('new-password', $user->fresh()->password))->toBeTrue();
});

it('refuses an email change of an account whose password is not a hash', function () {
    $user = mobileRefreshUser();
    $headers = mobileProfileHeaders($user);
    DB::table('users')->where('id', $user->id)->update(['password' => 'disabled']);

    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertJsonValidationErrors('current_password');
});

it('announces nothing when the host cancels saving an account', function () {
    Event::fake([Registered::class]);
    TestUser::creating(fn (TestUser $user) => $user->name !== 'Refused');
    TestUser::updating(fn () => false);

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Refused', 'email' => 'new@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertUnprocessable();
    Event::assertNotDispatched(Registered::class);
    expect(ApiToken::count())->toBe(0);

    $headers = mobileProfileHeaders(mobileRefreshUser());
    $this->putJson('/support/api/v1/mobile/auth/profile', ['name' => 'Changed'], $headers)->assertUnprocessable();
    $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => 'password123',
    ], $headers)->assertUnprocessable();
});

it('refuses a sign-in to an account whose password is not a hash', function () {
    $user = mobileRefreshUser();
    DB::table('users')->where('id', $user->id)->update(['password' => 'disabled']);

    $this->postJson('/support/api/v1/mobile/auth/login', ['email' => $user->email, 'password' => 'disabled'])
        ->assertUnprocessable()->assertJsonPath('message', 'Invalid credentials.');
});

it('deletes mobile tokens once a password reset is committed', function () {
    $user = mobileRefreshUser();
    ApiToken::createToken($user, 'Mobile Login', ['customer']);

    DB::transaction(function () use ($user) {
        event(new PasswordReset($user));
        // Until then a sign-in with the old password can still add one.
        ApiToken::createToken($user, 'Mobile Login', ['customer']);
    });

    expect(ApiToken::count())->toBe(0);
});

it('deletes mobile tokens with the password reset when another listener fails after it', function () {
    $user = mobileRefreshUser();
    ApiToken::createToken($user, 'Mobile Login', ['customer']);

    expect(fn () => DB::transaction(function () use ($user) {
        DB::afterCommit(fn () => throw new RuntimeException('Mail server down'));
        event(new PasswordReset($user));
    }))->toThrow(RuntimeException::class, 'Mail server down');

    expect(ApiToken::count())->toBe(0);
});

it('deletes mobile tokens in a transaction of its own, so a failure cannot spoil the reset', function () {
    $user = mobileRefreshUser();
    ApiToken::createToken($user, 'Mobile Login', ['customer']);
    $outside = Escalated::db()->transactionLevel();
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        if (str_starts_with($query->sql, 'delete')) {
            $levels[] = Escalated::db()->transactionLevel();
        }
    });

    event(new PasswordReset($user));

    expect($levels)->not->toBeEmpty()->and(min($levels))->toBe($outside + 1);
});

it('tries again when the database is locked while it deletes mobile tokens', function () {
    // Only an outermost transaction is retried, so step out of the test's own.
    $db = Escalated::db();
    $db->rollBack();
    $user = mobileRefreshUser();

    try {
        ApiToken::createToken($user, 'Mobile Login', ['customer']);
        $failed = false;
        $db->beforeExecuting(function ($sql) use (&$failed) {
            if (! $failed && str_starts_with($sql, 'delete')) {
                $failed = true;
                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
        });

        event(new PasswordReset($user));

        expect($failed)->toBeTrue()->and(ApiToken::count())->toBe(0);
    } finally {
        ApiToken::query()->delete();
        $user->delete();
        $db->beginTransaction();
    }
});

it('counts an IPv6 client by its network for failed sign-ins and refused tokens', function () {
    config(['escalated.api.rate_limit' => 2]);
    $limiter = app(MobileLoginLimiter::class);
    foreach (range(1, MobileLoginLimiter::FAILURES_PER_MINUTE) as $host) {
        expect($limiter->attempt('customer@example.com', "2001:db8:1:1::{$host}"))->toBeNull();
    }
    expect($limiter->attempt('customer@example.com', '2001:db8:1:1::99'))->not->toBeNull()
        ->and($limiter->attempt('customer@example.com', '2001:db8:1:2::1'))->toBeNull();

    $refused = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->getJson('/support/api/v1/mobile/auth/me', ['Authorization' => 'Bearer unknown']);
    $refused('2001:db8:1:1::1')->assertUnauthorized();
    $refused('2001:db8:1:1::2')->assertUnauthorized();
    $refused('2001:db8:1:1::3')->assertTooManyRequests();
    $refused('2001:db8:1:2::1')->assertUnauthorized();
});

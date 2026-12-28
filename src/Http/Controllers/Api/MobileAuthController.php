<?php

namespace Escalated\Laravel\Http\Controllers\Api;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Resources\MobileUserResource;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\MobileLoginLimiter;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    /** Attempts a minute at the current password when changing the email. */
    protected const PASSWORD_ATTEMPTS = 5;

    public function login(Request $request, MobileLoginLimiter $limiter): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        /** @var Model|null $user */
        $user = Escalated::userQuery()->useWritePdo()->where('email', $validated['email'])->first();

        // Count by the account's own address: a database collation can match
        // it to more than one spelling.
        $email = $user ? (string) $user->getAttribute('email') : $validated['email'];
        if (($retryAfter = $limiter->attempt($email, $request->ip())) !== null) {
            return $this->tooManyAttempts($retryAfter);
        }

        $hash = $user && app(TenantContext::class)->canAccess($user) ? (string) $user->getAttribute('password') : '';
        if (! Hash::isHashed($hash)) {
            // The same work as checking a password, so the time taken does
            // not tell whether the email has an account.
            Hash::make(Str::random(16));
        }

        if (! $this->passwordMatches($validated['password'], $hash)) {
            return $this->invalidCredentials();
        }

        $token = $this->issueToken($user, 'Mobile Login', $validated['password'], $hash);
        if ($token === null) {
            return $this->invalidCredentials();
        }

        $limiter->succeeded($email, $request->ip());

        return $this->tokenPayload($user, $token);
    }

    public function register(Request $request): JsonResponse
    {
        abort_if(app(TenantContext::class)->enabled(), 403, 'Register through the host application to establish merchant membership.');
        $userModel = Escalated::userModel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'email', 'max:255', ...$this->uniqueEmail(new $userModel)],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $hash = Hash::make($validated['password']);
        /** @var Model $user */
        $user = new $userModel;
        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $hash,
        ]);
        if (($retryAfter = $this->saveWithUniqueEmail($user)) !== null) {
            return $this->tooManyAttempts($retryAfter);
        }

        event(new Registered($user));

        $token = $this->issueToken($user, 'Mobile Registration', $validated['password'], $hash);

        return $token === null ? $this->invalidCredentials() : $this->tokenPayload($user, $token, 201);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var ApiToken|null $apiToken */
        $apiToken = $request->attributes->get('api_token');
        $apiToken?->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    public function refresh(Request $request): JsonResponse
    {
        /** @var ApiToken $apiToken */
        $apiToken = $request->attributes->get('api_token');
        $user = $request->user();

        // The token keeps its abilities and name, and never lives longer than
        // before: its expiry is the earlier of the original expiry and the
        // configured mobile token lifetime.
        $expiresAt = $this->configuredExpiry();

        if ($apiToken->expires_at && (! $expiresAt || $apiToken->expires_at->lt($expiresAt))) {
            $expiresAt = $apiToken->expires_at;
        }

        abort_unless(app(TenantContext::class)->canAccess($user), 403);

        $plainText = $apiToken->rotate($expiresAt);
        if ($plainText === null) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        return $this->tokenPayload($user, $plainText);
    }

    public function validateToken(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new MobileUserResource($request->user()),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new MobileUserResource($request->user()),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['bail', 'sometimes', 'email', 'max:255', ...$this->uniqueEmail($user)],
        ]);

        // fill() would skip an email the model guards.
        if (isset($validated['email']) && $validated['email'] !== $user->getAttribute('email') && ! $user->isFillable('email')) {
            throw ValidationException::withMessages(['email' => 'The email address cannot be changed here.']);
        }

        // What the model will store decides: a mutator may normalize the email.
        $user->fill($validated);
        $emailChanges = $user->isDirty('email');

        if ($emailChanges) {
            if (($retryAfter = $this->confirmPassword($request, $user)) !== null) {
                return $this->tooManyAttempts($retryAfter);
            }
            if (($retryAfter = $this->saveWithUniqueEmail($user, (string) $request->input('current_password'))) !== null) {
                return $this->tooManyAttempts($retryAfter);
            }
        } else {
            $this->saveOrFail($user, 'name');
        }

        if ($emailChanges && $user instanceof MustVerifyEmail) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'data' => new MobileUserResource($user->fresh()),
        ]);
    }

    /**
     * Unique whatever the case, since sign-in elsewhere (SSO) matches the
     * address case-insensitively. Rule::unique alone follows the collation.
     *
     * @return list<mixed>
     */
    protected function uniqueEmail(Model $user): array
    {
        return [
            Rule::unique($user::class, 'email')->ignore($user),
            function (string $attribute, mixed $value, \Closure $fail) use ($user) {
                $taken = $user->newQueryWithoutScopes()->useWritePdo()
                    ->whereRaw('LOWER(email) = ?', [Str::lower((string) $value)])
                    ->when($user->exists, fn ($query) => $query->whereKeyNot($user->getKey()))
                    ->exists();

                if ($taken) {
                    $fail('validation.unique')->translate();
                }
            },
        ];
    }

    /**
     * Save the user, checking the email again under a lock on the address in
     * lower case, so two mobile requests cannot both take it. Accounts the
     * host creates elsewhere do not use this lock. Seconds to wait while
     * another request holds it, null when saved. An existing user's address
     * is saved unverified, and only if $currentPassword is still right.
     *
     * @throws ValidationException
     */
    protected function saveWithUniqueEmail(Model $user, string $currentPassword = ''): ?int
    {
        $email = (string) $user->getAttribute('email');

        try {
            Cache::lock('escalated:mobile-email:'.hash('sha256', Str::lower($email)), 10)->block(3, function () use ($user, $email, $currentPassword) {
                Validator::make(['email' => $email], ['email' => ['bail', ...$this->uniqueEmail($user)]])->validate();
                $user->getConnection()->transaction(function () use ($user, $currentPassword) {
                    if (! $user->exists) {
                        $this->saveOrFail($user, 'email');

                        return;
                    }

                    // The whole row as it is now: a reset may have replaced
                    // the password since it was checked, and a host scope may
                    // have left columns out of $user.
                    $current = $user->newQueryWithoutScopes()->lockForUpdate()->find($user->getKey());
                    if (! $this->passwordMatches($currentPassword, (string) $current?->getAttribute('password'))) {
                        throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
                    }

                    $verifiable = array_key_exists('email_verified_at', $current->getAttributes());
                    if ($verifiable) {
                        // The real date, for observers.
                        $user->forceFill(['email_verified_at' => $current->getAttribute('email_verified_at')])
                            ->syncOriginalAttribute('email_verified_at')
                            ->forceFill(['email_verified_at' => null]);
                    }
                    $this->saveOrFail($user, 'email');
                    if ($verifiable && $user->wasChanged('email')) {
                        // save() leaves out a value that was null already,
                        // and an observer may have verified the old address.
                        $user->newQueryWithoutScopes()->whereKey($user->getKey())->toBase()->update(['email_verified_at' => null]);
                    }
                });
            });
        } catch (LockTimeoutException) {
            return 10;
        }

        return null;
    }

    /** @throws ValidationException when a host observer cancels the save */
    protected function saveOrFail(Model $user, string $field): void
    {
        if (! $user->save()) {
            throw ValidationException::withMessages([$field => 'The account could not be saved.']);
        }
    }

    /** False too for a stored value that is not a hash: the hasher throws on those. */
    protected function passwordMatches(string $password, string $hash): bool
    {
        return $hash !== '' && rescue(fn () => Hash::check($password, $hash), false, report: false);
    }

    /**
     * Check `current_password`. Seconds to wait after too many attempts,
     * null when it is right.
     *
     * @throws ValidationException
     */
    protected function confirmPassword(Request $request, Model $user): ?int
    {
        $password = $request->validate(['current_password' => ['required', 'string']])['current_password'];

        $limiter = app(RateLimiter::class);
        $key = 'escalated_mobile_password:'.$user->getKey();
        if ($limiter->hit($key, 60) > self::PASSWORD_ATTEMPTS) {
            return $limiter->availableIn($key);
        }

        if (! $this->passwordMatches($password, $this->currentPasswordHash($user))) {
            throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
        }

        $limiter->clear($key);

        return null;
    }

    protected function invalidCredentials(): JsonResponse
    {
        return response()->json(['message' => 'Invalid credentials.'], 422);
    }

    protected function tooManyAttempts(int $retryAfter): JsonResponse
    {
        return response()->json(['message' => 'Too many requests.', 'retry_after' => $retryAfter], 429)
            ->withHeaders(['Retry-After' => $retryAfter]);
    }

    protected function configuredExpiry(): ?\DateTimeInterface
    {
        $expiryDays = config('escalated.api.token_expiry_days');

        return is_numeric($expiryDays) ? now()->addDays((int) $expiryDays) : null;
    }

    /**
     * Create a mobile token for a user whose password was just checked or
     * set. A password reset deletes the tokens that exist at that moment, so
     * this looks at the password again afterwards; null when it was replaced.
     */
    protected function issueToken(Model $user, string $name, string $password, string $hash): ?string
    {
        abort_unless(app(TenantContext::class)->canAccess($user), 403);
        $token = ApiToken::createToken($user, $name, ['customer'], $this->configuredExpiry());

        $current = $this->currentPasswordHash($user);
        if ($current !== $hash && ! $this->passwordMatches($password, $current)) {
            $token['token']->delete();

            return null;
        }

        return $token['plainTextToken'];
    }

    /** From the write connection: a read replica may still have the old one. */
    protected function currentPasswordHash(Model $user): string
    {
        return (string) $user->newQueryWithoutScopes()->useWritePdo()->find($user->getKey())?->getAttribute('password');
    }

    protected function tokenPayload(mixed $user, string $plainText, int $status = 200): JsonResponse
    {
        return response()->json([
            'token' => $plainText,
            'user' => new MobileUserResource($user),
            'data' => [
                'token' => $plainText,
                'user' => new MobileUserResource($user),
            ],
        ], $status);
    }
}

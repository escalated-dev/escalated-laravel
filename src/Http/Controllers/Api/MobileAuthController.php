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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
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
        $user = Escalated::userQuery()->where('email', $validated['email'])->first();

        // Count by the account's own address: a database collation can match
        // it to more than one spelling.
        $email = $user ? (string) $user->getAttribute('email') : $validated['email'];
        if (($retryAfter = $limiter->attempt($email, $request->ip())) !== null) {
            return $this->tooManyAttempts($retryAfter);
        }

        $hash = $user && app(TenantContext::class)->canAccess($user) ? (string) $user->getAttribute('password') : '';
        if ($hash === '') {
            // The same work as checking a password, so the time taken does
            // not tell whether the email has an account.
            Hash::make(Str::random(16));
        }

        if ($hash === '' || ! Hash::check($validated['password'], $hash)) {
            $limiter->failed($email);

            return response()->json(['message' => 'Invalid credentials.'], 422);
        }

        $limiter->succeeded($email, $request->ip());

        return $this->tokenResponse($user, 'Mobile Login');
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

        /** @var Model $user */
        $user = new $userModel;
        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);
        $user->save();

        event(new Registered($user));

        return $this->tokenResponse($user, 'Mobile Registration', 201);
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

        // The replacement keeps the original abilities and name, and never
        // outlives the original token: its expiry is the earlier of the
        // original expiry and the configured mobile token lifetime.
        $abilities = $apiToken->abilities ?? ['customer'];
        $expiresAt = $this->configuredExpiry();

        if ($apiToken->expires_at && (! $expiresAt || $apiToken->expires_at->lt($expiresAt))) {
            $expiresAt = $apiToken->expires_at;
        }

        $name = $apiToken->name ?: 'Mobile Refresh';
        $apiToken->delete();

        return $this->tokenResponse($user, $name, 200, $abilities, $expiresAt);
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

        $emailChanges = isset($validated['email']) && $validated['email'] !== $user->getAttribute('email');
        if ($emailChanges && ($retryAfter = $this->confirmPassword($request, $user)) !== null) {
            return $this->tooManyAttempts($retryAfter);
        }

        $user->fill($validated);
        if ($emailChanges && array_key_exists('email_verified_at', $user->getAttributes())) {
            $user->forceFill(['email_verified_at' => null]);
        }
        $user->save();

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
                $taken = $user->newQueryWithoutScopes()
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

        $hash = (string) $user->getAttribute('password');
        if ($hash === '' || ! Hash::check($password, $hash)) {
            throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
        }

        $limiter->clear($key);

        return null;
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

    protected function tokenResponse(mixed $user, string $tokenName, int $status = 200, array $abilities = ['customer'], ?\DateTimeInterface $expiresAt = null): JsonResponse
    {
        abort_unless(app(TenantContext::class)->canAccess($user), 403);
        $expiresAt ??= $this->configuredExpiry();
        $token = ApiToken::createToken($user, $tokenName, $abilities, $expiresAt);

        return response()->json([
            'token' => $token['plainTextToken'],
            'user' => new MobileUserResource($user),
            'data' => [
                'token' => $token['plainTextToken'],
                'user' => new MobileUserResource($user),
            ],
        ], $status);
    }
}

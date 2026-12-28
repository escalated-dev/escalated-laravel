<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Support\AccessFeatures;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

class ApiTokenController extends Controller
{
    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(): mixed
    {
        $tokens = ApiToken::with('tokenable')->latest()->get()->map(fn ($token) => [
            'id' => $token->id,
            'name' => $token->name,
            // 'browser_extension' for a token minted by the extension sign-in,
            // null for one created here or by mobile sign-in.
            'kind' => $token->kind,
            'extension_id' => $token->extension_id,
            'user_name' => $token->tokenable?->name,
            'user_email' => $token->tokenable?->email,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'last_used_ip' => $token->last_used_ip,
            'expires_at' => $token->expires_at?->toIso8601String(),
            'is_expired' => $token->isExpired(),
            'created_at' => $token->created_at->toIso8601String(),
        ]);

        $userModel = Escalated::newUserModel();
        $query = Escalated::userQuery();
        $agentScope = config('escalated.authorization.agent_scope');
        if ($agentScope && is_callable($agentScope)) {
            $agentUsers = $agentScope($query)->get();
            // A host scope is not account-specific; tenant mode also needs a seat.
            if (app(TenantContext::class)->enabled()) {
                $agentUsers = $agentUsers->filter(fn ($user) => StaffAccess::isAgent($user));
            }
        } else {
            $agentUsers = $query->limit(500)->get()->filter(fn ($user) => StaffAccess::isAgent($user));
        }

        $users = $agentUsers->map(fn ($u) => ['id' => $u->getKey(), 'name' => $u->name, 'email' => $u->email])->values();

        return $this->renderer->render('Escalated/Admin/ApiTokens/Index', [
            'tokens' => $tokens,
            'users' => $users,
            'api_enabled' => config('escalated.api.enabled', false),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'user_id' => 'required|integer',
            'abilities' => 'required|array',
            'abilities.*' => 'string|in:agent,admin,*',
            'expires_in_days' => 'nullable|integer|min:1|max:365',
        ]);

        $userModel = Escalated::newUserModel();
        $user = Escalated::userQuery()->findOrFail($validated['user_id']);
        $this->ensureMayActAs($request, $user, 'user_id');

        $expiresAt = ! empty($validated['expires_in_days'])
            ? now()->addDays($validated['expires_in_days'])
            : null;

        $result = ApiToken::createToken($user, $validated['name'], $validated['abilities'], $expiresAt);

        return back()->with([
            'success' => 'API token created.',
            'plain_text_token' => $result['plainTextToken'],
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'abilities' => 'sometimes|array',
            'abilities.*' => 'string|in:agent,admin,*',
        ]);

        // Locked, so the abilities compared are the ones replaced.
        Escalated::db()->transaction(function () use ($request, $id, $validated) {
            $token = ApiToken::query()->lockForUpdate()->findOrFail($id);

            // Adding abilities is as good as a new token; a rename or fewer
            // abilities needs no check.
            $current = $token->abilities ?? [];
            if (! in_array('*', $current, true) && array_diff($validated['abilities'] ?? [], $current) !== []) {
                $this->ensureMayActAs($request, $token->tokenable, 'abilities');
            }

            $token->update($validated);
        });

        return back()->with('success', 'Token updated.');
    }

    public function destroy(int $id): RedirectResponse
    {
        ApiToken::findOrFail($id)->delete();

        return back()->with('success', 'Token revoked.');
    }

    /**
     * A token acts as its owner, so the owner must be staff and, while roles
     * & permissions is on, hold no permission the signed-in admin lacks. All
     * of it is read from the write connection, the admin's own right to manage
     * tokens too, so the answers belong together.
     *
     * @throws ValidationException
     */
    protected function ensureMayActAs(Request $request, mixed $owner, string $field): void
    {
        // Of the owner's own class, among the users this tenant may see.
        $owner = is_a($owner, Escalated::userModel())
            ? $owner->newQuery()->useWritePdo()
                ->withGlobalScope('escalated_host_visibility', fn ($query) => app(TenantContext::class)->scopeHost($query))
                ->find($owner->getKey())
            : null;
        if (! StaffAccess::isStaff($owner)) {
            throw ValidationException::withMessages([$field => 'API tokens can only be given to staff.']);
        }

        if (! AccessFeatures::rolesPermissions()) {
            return;
        }

        try {
            $missing = array_diff(
                ['api_token.manage', ...CheckPermission::userPermissionsOrFail($owner->getKey())],
                CheckPermission::userPermissionsOrFail($request->user()->getKey()),
            );
        } catch (\Throwable $e) {
            report($e);

            throw ValidationException::withMessages([$field => 'The permissions of this user could not be checked.']);
        }

        if ($missing !== []) {
            throw ValidationException::withMessages([$field => 'This user has permissions you do not have.']);
        }
    }
}

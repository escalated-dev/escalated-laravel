<?php

use Escalated\Laravel\Database\Seeders\PermissionSeeder;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    Gate::define('escalated-agent', fn ($user) => $user->is_agent || $user->is_admin);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
});

function adminUser(array $attrs = []): TestUser
{
    return TestUser::create(array_merge([
        'name' => 'Admin',
        'email' => 'admin-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
        'is_admin' => true,
        'is_agent' => true,
    ], $attrs));
}

function agentUser(array $attrs = []): TestUser
{
    return TestUser::create(array_merge([
        'name' => 'Agent Only',
        'email' => 'agent-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
        'is_agent' => true,
    ], $attrs));
}

it('admin can list api tokens', function () {
    $admin = adminUser();

    $this->actingAs($admin)
        ->get('/support/admin/api-tokens')
        ->assertOk();
});

it('admin can create api token', function () {
    $admin = adminUser();
    $agent = agentUser();

    $response = $this->actingAs($admin)
        ->post('/support/admin/api-tokens', [
            'name' => 'Desktop App',
            'user_id' => $agent->getKey(),
            'abilities' => ['agent'],
            'expires_in_days' => 30,
        ]);

    $response->assertRedirect();
    $response->assertSessionHas('plain_text_token');

    expect(ApiToken::count())->toBe(1);
    expect(ApiToken::first()->name)->toBe('Desktop App');
    expect(ApiToken::first()->tokenable_id)->toBe($agent->getKey());
});

it('admin can revoke api token', function () {
    $admin = adminUser();
    $agent = agentUser();

    $result = ApiToken::createToken($agent, 'To Revoke', ['agent']);

    $this->actingAs($admin)
        ->delete('/support/admin/api-tokens/'.$result['token']->id)
        ->assertRedirect();

    expect(ApiToken::count())->toBe(0);
});

it('admin can update api token', function () {
    $admin = adminUser();
    $agent = agentUser();

    $result = ApiToken::createToken($agent, 'Old Name', ['agent']);

    $this->actingAs($admin)
        ->patch('/support/admin/api-tokens/'.$result['token']->id, [
            'name' => 'New Name',
            'abilities' => ['agent', 'admin'],
        ])
        ->assertRedirect();

    $result['token']->refresh();
    expect($result['token']->name)->toBe('New Name');
    expect($result['token']->abilities)->toBe(['agent', 'admin']);
});

it('non-admin cannot access api token management', function () {
    $agent = agentUser();

    $this->actingAs($agent)
        ->get('/support/admin/api-tokens')
        ->assertStatus(403);
});

it('creates token with no expiration', function () {
    $admin = adminUser();
    $agent = agentUser();

    $this->actingAs($admin)
        ->post('/support/admin/api-tokens', [
            'name' => 'Never Expires',
            'user_id' => $agent->getKey(),
            'abilities' => ['*'],
        ])
        ->assertRedirect();

    expect(ApiToken::first()->expires_at)->toBeNull();
});

it('shows each token\'s kind and extension id on the admin list', function () {
    $admin = adminUser();
    $agent = agentUser();
    ApiToken::createToken($agent, 'Desktop App', ['agent']);
    ApiToken::createToken($agent, 'Browser extension (Escalated for Chrome)', ['agent'], null, 'browser_extension', str_repeat('a', 32));

    $response = $this->actingAs($admin)
        ->get('/support/admin/api-tokens')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Escalated/Admin/ApiTokens/Index', false)->has('tokens', 2));

    $tokens = collect($response->viewData('page')['props']['tokens'])->keyBy('name');

    expect($tokens['Desktop App']['kind'])->toBeNull()
        ->and($tokens['Desktop App']['extension_id'])->toBeNull()
        ->and($tokens['Browser extension (Escalated for Chrome)']['kind'])->toBe('browser_extension')
        ->and($tokens['Browser extension (Escalated for Chrome)']['extension_id'])->toBe(str_repeat('a', 32));
});

it('creates tokens only for staff', function () {
    $customer = TestUser::create(['name' => 'Customer', 'email' => 'customer@example.com', 'password' => 'x']);

    $this->actingAs(adminUser())
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $customer->getKey(), 'abilities' => ['*']])
        ->assertSessionHasErrors('user_id');

    expect(ApiToken::count())->toBe(0);
});

function tokenRole(TestUser $user, array $permissions): void
{
    $role = Role::create(['name' => 'Role '.$user->getKey(), 'slug' => 'role-'.$user->getKey()]);
    $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));
    $role->users()->attach($user->getKey());
}

it('with roles on, refuses a token for someone with permissions the creator lacks', function () {
    (new PermissionSeeder)->run();
    config(['escalated.access.roles_permissions' => true]);
    [$creator, $peer, $senior] = [adminUser(), agentUser(), adminUser()];
    tokenRole($creator, ['api_token.view', 'api_token.manage', 'ticket.view']);
    tokenRole($peer, ['ticket.view']);
    tokenRole($senior, ['ticket.view', 'ticket.delete']);
    $create = fn (TestUser $target) => $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $target->getKey(), 'abilities' => ['agent']]);

    $create($senior)->assertSessionHasErrors('user_id');
    expect(ApiToken::count())->toBe(0);

    $create($peer)->assertSessionHasNoErrors();
    $create($creator)->assertSessionHasNoErrors();
    expect(ApiToken::count())->toBe(2);
});

it('checks the token owner again before adding abilities, not for a rename or fewer abilities', function () {
    (new PermissionSeeder)->run();
    config(['escalated.access.roles_permissions' => true]);
    [$creator, $senior] = [adminUser(), adminUser()];
    tokenRole($creator, ['api_token.view', 'api_token.manage']);
    tokenRole($senior, ['ticket.delete']);
    $token = ApiToken::createToken($senior, 'Senior', ['agent'])['token'];
    $update = fn (array $data) => $this->actingAs($creator)->patch('/support/admin/api-tokens/'.$token->id, $data);

    $update(['abilities' => ['agent', 'admin']])->assertSessionHasErrors('abilities');
    $update(['abilities' => ['*']])->assertSessionHasErrors('abilities');
    expect($token->fresh()->abilities)->toBe(['agent']);

    $update(['name' => 'Renamed', 'abilities' => ['agent']])->assertSessionHasNoErrors();
    $token->update(['abilities' => ['*']]);
    $update(['abilities' => ['agent']])->assertSessionHasNoErrors();
    expect($token->fresh()->name)->toBe('Renamed')->and($token->fresh()->abilities)->toBe(['agent']);
});

it('does not add staff abilities to a customer\'s token', function () {
    $customer = TestUser::create(['name' => 'Customer', 'email' => 'customer@example.com', 'password' => 'x']);
    $token = ApiToken::createToken($customer, 'Mobile Login', ['customer'])['token'];

    $this->actingAs(adminUser())->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');

    expect($token->fresh()->abilities)->toBe(['customer']);
});

it('refuses a token when the permissions of its owner cannot be read', function () {
    (new PermissionSeeder)->run();
    config(['escalated.access.roles_permissions' => true]);
    [$creator, $senior] = [adminUser(), adminUser()];
    tokenRole($creator, ['api_token.view', 'api_token.manage']);
    tokenRole($senior, ['ticket.delete']);
    $token = ApiToken::createToken($senior, 'Senior', ['agent'])['token'];
    // The owner is loaded after the route has checked the creator.
    $failing = false;
    TestUser::retrieved(function (TestUser $user) use ($senior, &$failing) {
        $failing = $failing || $user->is($senior);
    });
    DB::listen(function ($query) use (&$failing) {
        if ($failing && str_contains($query->sql, 'role_permission')) {
            throw new RuntimeException('Lookup failed.');
        }
    });

    $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $senior->getKey(), 'abilities' => ['agent']])
        ->assertSessionHasErrors('user_id');
    $failing = false;
    $this->actingAs($creator)
        ->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');

    expect(ApiToken::count())->toBe(1)->and($token->fresh()->abilities)->toBe(['agent']);
});

/** A user model whose rows are never staff, whatever the base model says. */
class ContractorUser extends TestUser
{
    protected $table = 'users';

    public function getIsAdminAttribute(): bool
    {
        return false;
    }

    public function getIsAgentAttribute(): bool
    {
        return false;
    }
}

it('checks the owner as the class the token names', function () {
    $contractor = ContractorUser::findOrFail(adminUser()->id);
    $token = ApiToken::createToken($contractor, 'Contractor', ['customer'])['token'];

    $this->actingAs(adminUser())
        ->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');
});

/** Signs in to the host too, but is not the configured user model. */
class PartnerUser extends User
{
    protected $table = 'users';
}

it('adds no abilities to a token of another kind of user', function () {
    $partner = PartnerUser::findOrFail(adminUser()->id);
    $token = ApiToken::createToken($partner, 'Partner', ['customer'])['token'];

    $this->actingAs(adminUser())
        ->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');
});

it('compares and saves the abilities of a token in one transaction', function () {
    $token = ApiToken::createToken(adminUser(), 'Token', ['agent'])['token'];
    $outside = Escalated::db()->transactionLevel();
    $levels = [];
    ApiToken::retrieved(function () use (&$levels) {
        $levels[] = Escalated::db()->transactionLevel();
    });
    ApiToken::updating(function () use (&$levels) {
        $levels[] = Escalated::db()->transactionLevel();
    });

    $this->actingAs(adminUser())->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['admin']])->assertSessionHasNoErrors();

    expect($levels)->toBe([$outside + 1, $outside + 1]);
});

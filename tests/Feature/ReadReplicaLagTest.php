<?php

use Escalated\Laravel\Contracts\TenantResolver;
use Escalated\Laravel\Database\Seeders\PermissionSeeder;
use Escalated\Laravel\Mail\NewsletterMail;
use Escalated\Laravel\Models\ApiToken;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterDelivery;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Services\Newsletter\BounceSuppressionStore;
use Escalated\Laravel\Services\Newsletter\NewsletterDispatcherService;
use Escalated\Laravel\Services\SsoUserResolver;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tests\Fixtures\TestTenantResolver;
use Escalated\Laravel\Tests\Fixtures\TestUser;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;

/*
 * Runs on a connection with separate read and write databases, whatever the
 * suite's own database is. The read one only changes in replicate().
 */
beforeEach(function () {
    $this->configured = ['database.default' => config('database.default'), 'escalated.connection' => config('escalated.connection')];
    $this->files = [tempnam(sys_get_temp_dir(), 'esc'), tempnam(sys_get_temp_dir(), 'esc')];
    config([
        'database.connections.split' => ['driver' => 'sqlite', 'prefix' => '', 'database' => $this->files[0]],
        'database.default' => 'split',
        'escalated.connection' => 'split',
    ]);
    $this->artisan('migrate', [
        '--database' => 'split', '--realpath' => true,
        '--path' => [realpath(__DIR__.'/../../database/migrations'), realpath(__DIR__.'/../Fixtures/migrations')],
    ])->assertSuccessful();
    config([
        'database.connections.split.write' => ['database' => $this->files[0]],
        'database.connections.split.read' => ['database' => $this->files[1]],
    ]);
    replicate($this->files);
});

afterEach(function () {
    // The test case rolls its own migrations back after this.
    config($this->configured);
    DB::purge('split');
    array_map(unlink(...), $this->files);
});

function replicate(array $files): void
{
    DB::purge('split');
    copy($files[0], $files[1]);
}

function replicaUser(string $email = 'customer@example.com', array $attributes = []): TestUser
{
    return TestUser::create(['name' => 'Customer', 'email' => $email, 'password' => bcrypt('password123'), ...$attributes]);
}

function replicaRole(TestUser $user, array $permissions): void
{
    $role = Role::create(['name' => 'Role '.$user->getKey(), 'slug' => 'role-'.$user->getKey()]);
    $role->permissions()->sync(Permission::on('split')->useWritePdo()->whereIn('slug', $permissions)->pluck('id'));
    $role->users()->attach($user->getKey());
}

it('reads from the replica until it catches up', function () {
    replicaUser();
    expect(TestUser::count())->toBe(0);
    replicate($this->files);
    expect(TestUser::count())->toBe(1);
});

it('does not sign in with a password that was just reset', function () {
    $user = replicaUser();
    replicate($this->files);
    $user->forceFill(['password' => bcrypt('new-password')])->save();

    $this->postJson('/support/api/v1/mobile/auth/login', ['email' => $user->email, 'password' => 'password123'])
        ->assertUnprocessable();
    expect(ApiToken::query()->useWritePdo()->count())->toBe(0);

    $this->postJson('/support/api/v1/mobile/auth/login', ['email' => $user->email, 'password' => 'new-password'])
        ->assertOk();
});

it('does not accept a password that was just reset for an email change', function () {
    $user = replicaUser();
    $token = ApiToken::createToken($user, 'Mobile Login', ['customer'])['plainTextToken'];
    replicate($this->files);
    // Not through the model, which would sign the user out.
    TestUser::whereKey($user->getKey())->update(['password' => bcrypt('new-password')]);
    $change = fn (string $password) => $this->putJson('/support/api/v1/mobile/auth/profile', [
        'email' => 'changed@example.com', 'current_password' => $password,
    ], ['Authorization' => 'Bearer '.$token]);

    $change('password123')->assertJsonValidationErrors('current_password');
    $change('new-password')->assertOk();
});

it('deletes a mobile token issued just before a password reset', function () {
    $user = replicaUser();
    ApiToken::createToken($user, 'Mobile Login', ['customer']);

    event(new PasswordReset($user));

    expect(ApiToken::query()->useWritePdo()->count())->toBe(0);
});

it('sees an email taken a moment ago in another letter case', function () {
    replicaUser('Owner@Example.com');

    $this->postJson('/support/api/v1/mobile/auth/register', [
        'name' => 'Other', 'email' => 'owner@example.com',
        'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertJsonValidationErrors('email');
});

it('matches an SSO email to a user created a moment ago', function () {
    config(['escalated.sso.create_users' => true]);
    $user = replicaUser('Owner@Example.com');

    $resolved = app(SsoUserResolver::class)->resolve(['email' => 'owner@example.com', 'name' => 'Owner', 'role' => '']);

    expect($resolved->getKey())->toBe($user->getKey());
});

it('checks API token changes against permissions and abilities as they are now', function () {
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Gate::define('escalated-agent', fn ($user) => (bool) ($user->is_agent || $user->is_admin));
    config(['escalated.access.roles_permissions' => true]);
    (new PermissionSeeder)->run();
    $creator = replicaUser('creator@example.com', ['is_admin' => true]);
    $senior = replicaUser('senior@example.com', ['is_admin' => true]);
    replicaRole($creator, ['api_token.view', 'api_token.manage']);
    $token = ApiToken::createToken($senior, 'Senior', ['*'])['token'];
    replicate($this->files);
    replicaRole($senior, ['ticket.delete']);
    $token->update(['abilities' => ['agent']]);

    $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $senior->getKey(), 'abilities' => ['agent']])
        ->assertSessionHasErrors('user_id');
    $this->actingAs($creator)
        ->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');

    $tokens = ApiToken::query()->useWritePdo()->get();
    expect($tokens)->toHaveCount(1)->and($tokens[0]->abilities)->toBe(['agent']);
});

it('checks the admin and the token owner as they are now when changing API tokens', function () {
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Gate::define('escalated-agent', fn ($user) => (bool) ($user->is_agent || $user->is_admin));
    config(['escalated.access.roles_permissions' => true]);
    (new PermissionSeeder)->run();
    $creator = replicaUser('creator@example.com', ['is_admin' => true]);
    $senior = replicaUser('senior@example.com', ['is_admin' => true]);
    $left = replicaUser('left@example.com', ['is_admin' => true]);
    replicaRole($creator, ['api_token.view', 'api_token.manage']);
    replicaRole($senior, ['ticket.delete']);
    $token = ApiToken::createToken($left, 'Left', ['agent'])['token'];
    replicate($this->files);
    $left->forceFill(['is_admin' => false])->save();

    $this->actingAs($creator)->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])->assertSessionHasErrors('abilities');
    $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $left->getKey(), 'abilities' => ['agent']])
        ->assertSessionHasErrors('user_id');

    // The creator's role was replaced: no longer allowed to manage tokens.
    Role::query()->useWritePdo()->where('slug', 'role-'.$creator->getKey())->firstOrFail()->permissions()
        ->sync(Permission::on('split')->useWritePdo()->where('slug', 'ticket.delete')->pluck('id'));
    $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $senior->getKey(), 'abilities' => ['agent']])
        ->assertSessionHasErrors('user_id');

    expect(ApiToken::query()->useWritePdo()->count())->toBe(1);
});

it('gives no API token to a user the tenant can no longer see', function () {
    Gate::define('escalated-admin', fn ($user) => (bool) $user->is_admin);
    Gate::define('escalated-agent', fn ($user) => (bool) ($user->is_agent || $user->is_admin));
    $creator = replicaUser('creator@example.com', ['is_admin' => true]);
    $owner = replicaUser('owner@example.com', ['is_admin' => true]);
    $resolver = new class extends TestTenantResolver
    {
        public function scope(Builder $query, string $tenantId): void
        {
            $query->where('name', '!=', 'Hidden');
        }
    };
    $resolver->members = ['a' => [$creator->id, $owner->id]];
    $resolver->selected = 'a';
    app()->instance(TenantResolver::class, $resolver);
    config(['escalated.tenancy.enabled' => true]);
    replicate($this->files);
    $token = app(TenantContext::class)->run('a', fn () => ApiToken::createToken($owner, 'Owner', ['agent'])['token']);
    replicate($this->files);
    $owner->forceFill(['name' => 'Hidden'])->save();

    $this->actingAs($creator)
        ->post('/support/admin/api-tokens', ['name' => 'Token', 'user_id' => $owner->id, 'abilities' => ['agent']])
        ->assertSessionHasErrors('user_id');
    $this->actingAs($creator)
        ->patch('/support/admin/api-tokens/'.$token->id, ['abilities' => ['*']])
        ->assertSessionHasErrors('abilities');
});

it('sends no newsletter to somebody who opted out or bounced a moment ago', function () {
    Mail::fake();
    config(['escalated.enable_newsletters' => true]);
    $list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $newsletter = Newsletter::create(['subject' => 'Hi', 'from_email' => 'f@example.com', 'target_list_id' => $list->id, 'body_markdown' => 'hello', 'status' => 'sending']);
    foreach (['left', 'bounced', 'kept'] as $name) {
        $contact = Contact::create(['email' => $name.'@example.com']);
        NewsletterDelivery::create(['newsletter_id' => $newsletter->id, 'contact_id' => $contact->id, 'email_at_send' => $contact->email, 'status' => 'pending', 'tracking_token' => $name]);
    }
    replicate($this->files);
    Contact::where('email', 'left@example.com')->update(['marketing_opt_out_at' => now()]);
    app(BounceSuppressionStore::class)->markBounced('bounced@example.com');

    app(NewsletterDispatcherService::class)->dispatchBatch();

    expect(NewsletterDelivery::query()->useWritePdo()->orderBy('id')->pluck('status')->all())->toBe(['suppressed', 'suppressed', 'sent'])
        ->and(NewsletterDelivery::query()->useWritePdo()->whereNotNull('claimed_at')->count())->toBe(0);
    Mail::assertSent(NewsletterMail::class, 1);
});

it('goes by the mobile tokens as they are now', function (bool $tenancy) {
    $user = replicaUser();
    if ($tenancy) {
        $resolver = new TestTenantResolver;
        $resolver->members = ['a' => [$user->id]];
        app()->instance(TenantResolver::class, $resolver);
        config(['escalated.tenancy.enabled' => true]);
        replicate($this->files);
    }
    $create = fn () => ApiToken::createToken($user, 'Mobile Login', ['customer']);
    [$kept, $rotated] = $tenancy ? app(TenantContext::class)->run('a', fn () => [$create(), $create()]) : [$create(), $create()];
    replicate($this->files);
    $me = fn (string $token) => $this->getJson('/support/api/v1/mobile/auth/me', ['Authorization' => 'Bearer '.$token]);
    $me($kept['plainTextToken'])->assertOk();

    $rotate = fn () => $rotated['token']->rotate(null);
    $new = $tenancy ? app(TenantContext::class)->run('a', $rotate) : $rotate();
    $me($rotated['plainTextToken'])->assertUnauthorized();
    $me($new)->assertOk();

    event(new PasswordReset($user));
    $me($kept['plainTextToken'])->assertUnauthorized();
})->with(['without tenants' => false, 'with tenants' => true]);

<?php

use Escalated\Laravel\Escalated;
use Escalated\Laravel\EscalatedServiceProvider;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Role;
use Escalated\Laravel\Services\Newsletter\NewsletterPlannerService;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    config(['escalated.enable_newsletters' => true, 'escalated.access.roles_permissions' => true]);
    Gate::define('escalated-admin', fn ($user) => $user->is_admin);
    (fn () => $this->registerNewsletterRoutes())->call(app()->getProvider(EscalatedServiceProvider::class));

    $this->list = NewsletterList::create(['name' => 'L', 'kind' => 'static']);
    $this->newsletter = fn (string $status) => Newsletter::create([
        'subject' => 'Before', 'from_email' => 'f@example.com', 'target_list_id' => $this->list->id, 'body_markdown' => 'hi',
        'status' => $status, 'scheduled_at' => $status === 'scheduled' ? now()->addDay() : null,
    ]);
    $this->editor = function (string ...$slugs) {
        $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'newsletters']));
        }
        $user = $this->createAdmin();
        $role->users()->attach($user->id);

        return $user;
    };
    $this->form = fn (string $status) => ['subject' => 'After', 'from_email' => 'f@example.com', 'target_list_id' => $this->list->id, 'status' => $status];
});

it('refuses to change a newsletter that is going out or was sent', function (string $status) {
    $newsletter = ($this->newsletter)($status);

    $this->actingAs(($this->editor)('newsletters.manage', 'newsletters.send'))
        ->put("/admin/newsletters/{$newsletter->id}", ($this->form)('draft'))->assertStatus(422);

    expect($newsletter->fresh()->subject)->toBe('Before')->and($newsletter->fresh()->status)->toBe($status);
})->with(['sending', 'paused', 'sent', 'failed']);

it('needs the send permission to change a scheduled newsletter', function () {
    $newsletter = ($this->newsletter)('scheduled');

    $this->actingAs(($this->editor)('newsletters.manage'))
        ->put("/admin/newsletters/{$newsletter->id}", ($this->form)('draft'))->assertForbidden();

    expect($newsletter->fresh()->subject)->toBe('Before');
});

it('lets the right people edit drafts and scheduled newsletters', function (string $status, array $permissions) {
    $newsletter = ($this->newsletter)($status);

    $this->actingAs(($this->editor)(...$permissions))
        ->put("/admin/newsletters/{$newsletter->id}", ($this->form)('draft'))->assertRedirect();

    expect($newsletter->fresh()->subject)->toBe('After');
})->with([
    ['draft', ['newsletters.manage']],
    ['scheduled', ['newsletters.manage', 'newsletters.send']],
]);

it('checks the status the newsletter has when it is saved', function (string $status, int $response) {
    $newsletter = ($this->newsletter)('draft');
    $user = ($this->editor)('newsletters.manage');
    // Another request changes the row right after this one has loaded it.
    $loaded = false;
    Newsletter::retrieved(function (Newsletter $model) use (&$loaded, $status) {
        if (! $loaded) {
            $loaded = true;
            Newsletter::whereKey($model->id)->update(['status' => $status]);
        }
    });

    $this->actingAs($user)->put("/admin/newsletters/{$newsletter->id}", ($this->form)('draft'))->assertStatus($response);

    expect($newsletter->fresh()->subject)->toBe('Before')->and($newsletter->fresh()->status)->toBe($status);
})->with([['scheduled', 403], ['sending', 422]]);

it('does not delete a draft that starts sending meanwhile', function () {
    $newsletter = ($this->newsletter)('draft');
    $user = ($this->editor)('newsletters.manage');
    $loaded = false;
    Newsletter::retrieved(function (Newsletter $model) use (&$loaded) {
        if (! $loaded) {
            $loaded = true;
            Newsletter::whereKey($model->id)->update(['status' => 'sending']);
        }
    });

    $this->actingAs($user)->delete("/admin/newsletters/{$newsletter->id}")->assertUnprocessable();

    expect($newsletter->fresh()?->status)->toBe('sending');
});

it('does not send a scheduled newsletter that was turned back into a draft', function () {
    $newsletter = ($this->newsletter)('scheduled');
    Newsletter::whereKey($newsletter->id)->update(['scheduled_at' => now()->subMinute()]);
    $loaded = false;
    Newsletter::retrieved(function (Newsletter $model) use (&$loaded) {
        if (! $loaded) {
            $loaded = true;
            Newsletter::whereKey($model->id)->update(['status' => 'draft']);
        }
    });

    $this->artisan('escalated:newsletters:dispatch')->assertSuccessful();

    expect($newsletter->fresh()->status)->toBe('draft');
});

it('previews and test-sends a newsletter without signed tracking links', function () {
    $form = ['body_markdown' => '[Offer](https://landing.example/) [Bad](javascript:alert(1))'] + ($this->form)('draft');
    $user = ($this->editor)('newsletters.manage', 'newsletters.send');

    $html = $this->actingAs($user)->postJson('/admin/newsletters/preview', $form)->assertOk()->json('html');
    expect($html)->toContain('href="https://landing.example/"')->not->toContain('/escalated/n/c/')->not->toContain('javascript:');

    config(['mail.default' => 'array']);
    $this->postJson('/admin/newsletters/test', $form)->assertOk();
    $mail = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
    expect($mail)->toContain('href="https://landing.example/"')->not->toContain('/escalated/n/c/');
});

it('keeps a newsletter scheduled when its deliveries cannot be created, and plans the others', function () {
    $broken = ($this->newsletter)('scheduled');
    $other = ($this->newsletter)('scheduled');
    Newsletter::query()->update(['scheduled_at' => now()->subMinute()]);
    $planner = Mockery::mock(NewsletterPlannerService::class);
    $planner->shouldReceive('plan')->twice()->andReturnUsing(function (Newsletter $newsletter) use ($broken) {
        // No other process may see it as sending before its deliveries exist.
        expect(Escalated::db()->transactionLevel())->toBeGreaterThan($this->level);
        if ($newsletter->is($broken)) {
            throw new RuntimeException('no recipients');
        }
    });
    app()->instance(NewsletterPlannerService::class, $planner);
    $this->level = Escalated::db()->transactionLevel();

    $this->artisan('escalated:newsletters:dispatch')->assertFailed();

    expect($broken->fresh()->status)->toBe('scheduled')->and($other->fresh()->status)->not->toBe('scheduled');
});

it('saves and plans a newsletter together when it is sent at once', function (string $method) {
    $planner = Mockery::mock(NewsletterPlannerService::class);
    $planner->shouldReceive('plan')->once()->andThrow(new RuntimeException('no recipients'));
    app()->instance(NewsletterPlannerService::class, $planner);
    config(['mail.default' => 'log']);
    $newsletter = ($this->newsletter)('draft');
    $user = ($this->editor)('newsletters.manage', 'newsletters.send');

    $this->actingAs($user)->{$method}('/admin/newsletters'.($method === 'put' ? "/{$newsletter->id}" : ''), ($this->form)('sending'))->assertStatus(500);

    expect(Newsletter::pluck('status')->all())->toBe(['draft']);
})->with(['post', 'put']);

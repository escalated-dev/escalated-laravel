<?php

use Escalated\Laravel\EscalatedServiceProvider;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Permission;
use Escalated\Laravel\Models\Role;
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

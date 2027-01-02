<?php

namespace Escalated\Laravel;

use Escalated\Laravel\Bridge\PluginBridge;
use Escalated\Laravel\Console\Commands\AssignLegacyTenantCommand;
use Escalated\Laravel\Console\Commands\AssignRoleCommand;
use Escalated\Laravel\Console\Commands\CheckSlaCommand;
use Escalated\Laravel\Console\Commands\CleanupAbandonedChatsCommand;
use Escalated\Laravel\Console\Commands\CloseIdleChatsCommand;
use Escalated\Laravel\Console\Commands\CloseResolvedCommand;
use Escalated\Laravel\Console\Commands\DispatchNewslettersCommand;
use Escalated\Laravel\Console\Commands\EvaluateEscalationsCommand;
use Escalated\Laravel\Console\Commands\ImportCommand;
use Escalated\Laravel\Console\Commands\InstallCommand;
use Escalated\Laravel\Console\Commands\PluginCommand;
use Escalated\Laravel\Console\Commands\PluginInstallCommand;
use Escalated\Laravel\Console\Commands\PollImapCommand;
use Escalated\Laravel\Console\Commands\PrivatizeAttachmentsCommand;
use Escalated\Laravel\Console\Commands\ProcessDelayedActionsCommand;
use Escalated\Laravel\Console\Commands\ProcessSlackInboxCommand;
use Escalated\Laravel\Console\Commands\ProvisionTenantCommand;
use Escalated\Laravel\Console\Commands\PurgeActivitiesCommand;
use Escalated\Laravel\Console\Commands\PurgeExpiredDataCommand;
use Escalated\Laravel\Console\Commands\ResetTwoFactorCommand;
use Escalated\Laravel\Console\Commands\RetryTenantBatchCommand;
use Escalated\Laravel\Console\Commands\RetryTenantJobsCommand;
use Escalated\Laravel\Console\Commands\RunAutomationsCommand;
use Escalated\Laravel\Console\Commands\RunPluginCronCommand;
use Escalated\Laravel\Console\Commands\RunTenantCommand;
use Escalated\Laravel\Console\Commands\WakeSnoozedTicketsCommand;
use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Contracts\TenantCatalog;
use Escalated\Laravel\Contracts\TenantResolver;
use Escalated\Laravel\Enums\ChatStatus;
use Escalated\Laravel\Http\Controllers\Admin\ApiTokenController;
use Escalated\Laravel\Http\InertiaErrorPage;
use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Http\Middleware\DenyFraming;
use Escalated\Laravel\Http\Middleware\EnforceRoutePermissions;
use Escalated\Laravel\Http\Middleware\EnsureIsAdmin;
use Escalated\Laravel\Http\Middleware\KeepBrowserSession;
use Escalated\Laravel\Http\Middleware\LimitRefusedTokens;
use Escalated\Laravel\Http\Middleware\RequireTwoFactor;
use Escalated\Laravel\Http\Middleware\ResolveTenant;
use Escalated\Laravel\Http\Middleware\ResolveTicketByReference;
use Escalated\Laravel\Http\Middleware\WidgetCors;
use Escalated\Laravel\Models\AgentProfile;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Services\AgentNotificationFeed;
use Escalated\Laravel\Services\ImportService;
use Escalated\Laravel\Services\PluginService;
use Escalated\Laravel\Services\PluginUIService;
use Escalated\Laravel\Services\TicketActionRegistry;
use Escalated\Laravel\Services\TwoFactorService;
use Escalated\Laravel\Support\AccessFeatures;
use Escalated\Laravel\Support\AdminNavigation;
use Escalated\Laravel\Support\AgentChats;
use Escalated\Laravel\Support\AgentStatus;
use Escalated\Laravel\Support\ClientAddress;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Support\GuestRateLimits;
use Escalated\Laravel\Support\HookManager;
use Escalated\Laravel\Support\McpSettings;
use Escalated\Laravel\Support\RecurringCommands;
use Escalated\Laravel\Support\StaffAccess;
use Escalated\Laravel\Support\TwoFactorSession;
use Escalated\Laravel\Tenancy\TenantBackgroundConnector;
use Escalated\Laravel\Tenancy\TenantBroadcast;
use Escalated\Laravel\Tenancy\TenantContext;
use Escalated\Laravel\Tenancy\TenantDeferredConnector;
use Escalated\Laravel\Tenancy\TenantPresenceVerifier;
use Escalated\Laravel\Tenancy\TenantQueueContext;
use Escalated\Laravel\Tenancy\TenantSyncConnector;
use Escalated\Laravel\Tenancy\UnconfiguredTenantCatalog;
use Escalated\Laravel\Tenancy\UnconfiguredTenantResolver;
use Escalated\Laravel\UI\InertiaUiRenderer;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\BackgroundQueue;
use Illuminate\Queue\DeferredQueue;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Queue;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Inertia\Inertia;

class EscalatedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/escalated.php', 'escalated');

        $this->app->scoped(TenantContext::class);
        $this->app->singleton(TenantQueueContext::class);
        // Register before framework boot listeners hydrate queued Context models.
        $this->app['events']->listen(JobProcessing::class, static fn ($event) => app(TenantQueueContext::class)->begin($event->job));
        $this->app['events']->listen(JobAttempted::class, static fn ($event) => app(TenantQueueContext::class)->finish($event->job));
        $this->app['events']->listen(Looping::class, static fn () => app(TenantQueueContext::class)->clear());
        $this->callAfterResolving('queue', function ($queue) {
            $queue->addConnector('sync', fn () => new TenantSyncConnector);
            if (class_exists(DeferredQueue::class)) {
                $queue->addConnector('deferred', fn () => new TenantDeferredConnector);
            }
            if (class_exists(BackgroundQueue::class)) {
                $queue->addConnector('background', fn () => new TenantBackgroundConnector);
            }
        });
        $this->app->bind(TenantCatalog::class, fn ($app) => $app->make(config('escalated.tenancy.catalog') ?: UnconfiguredTenantCatalog::class));
        $this->app->extend('validation.presence', fn ($verifier, $app) => new TenantPresenceVerifier($app['db'], $verifier));
        $this->app->bind(TenantResolver::class, function ($app) {
            return $app->make(config('escalated.tenancy.resolver')
                ?: UnconfiguredTenantResolver::class);
        });

        $this->app->singleton(EscalatedManager::class, function ($app) {
            return new EscalatedManager;
        });

        // Register hook manager singleton
        $this->app->singleton('escalated.hooks', function ($app) {
            return new HookManager;
        });

        // Register plugin UI service singleton
        $this->app->singleton(PluginUIService::class, function ($app) {
            return new PluginUIService;
        });

        $this->app->singleton(ImportService::class);

        $this->app->singleton(TicketActionRegistry::class, function ($app) {
            $registry = new TicketActionRegistry($app);

            foreach (config('escalated.ticket_actions.actions', []) as $action) {
                $registry->register($action);
            }

            return $registry;
        });

        // Register the plugin bridge as a singleton.
        // The bridge manages the Node.js plugin runtime subprocess and is
        // reused for every request in the same PHP-FPM worker.
        $this->app->singleton(PluginBridge::class, function ($app) {
            return new PluginBridge;
        });

        // Register UI renderer — Inertia by default, swappable by the host app
        $this->app->singleton(
            EscalatedUiRenderer::class,
            function () {
                if ($this->uiEnabled()) {
                    return new InertiaUiRenderer;
                }

                throw new \RuntimeException(
                    'Escalated UI is disabled. Set escalated.ui.enabled=true or provide a custom EscalatedUiRenderer binding.'
                );
            }
        );
    }

    /**
     * Settings are read once and kept (EscalatedSettings::get). Start each
     * request, queued job and Octane operation from the database, so a
     * long-running process never keeps a value another one has changed.
     */
    protected function flushSettingsBetweenOperations(): void
    {
        EscalatedSettings::flushCache();

        $this->app['events']->listen([
            RequestHandled::class,
            JobProcessing::class,
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\TaskReceived',
            'Laravel\Octane\Events\TickReceived',
        ], fn () => EscalatedSettings::flushCache());
    }

    public function boot(): void
    {
        GuestRateLimits::register();
        RateLimiter::for('escalated-two-factor', fn ($request) => Limit::perMinute(5)
            ->by('escalated-two-factor:'.($request->user()?->getAuthIdentifier() ?? ClientAddress::key($request->ip()))));
        // Starting a SAML sign-in stores a row; generous for an office behind one address.
        // It runs before the feature check, so off means no limit and a plain 404.
        RateLimiter::for('escalated-sso-login', fn ($request) => AccessFeatures::sso()
            ? Limit::perMinute(120)->by('escalated-sso-login:'.ClientAddress::key($request->ip()))
            : Limit::none());
        foreach (['tickets' => 10, 'replies' => 30] as $purpose => $default) {
            RateLimiter::for('escalated-customer-'.$purpose, fn ($request) => config('escalated.customer_rate_limits.enabled', true)
                ? Limit::perMinute(max(1, (int) config("escalated.customer_rate_limits.{$purpose}_per_minute", $default)))
                    ->by("escalated-customer-{$purpose}:".($request->user()?->getAuthIdentifier() ?? ClientAddress::key($request->ip())))
                : Limit::none());
        }
        $this->flushSettingsBetweenOperations();
        Queue::createPayloadUsing(static fn () => app(TenantQueueContext::class)->payload());
        $this->callAfterResolving(Kernel::class, function ($kernel) {
            $kernel->addToMiddlewarePriorityBefore(
                [SubstituteBindings::class, ResolveTicketByReference::class],
                ResolveTenant::class,
            );
            foreach (config('escalated.tenancy.middleware', []) as $middleware) {
                $kernel->addToMiddlewarePriorityBefore(ResolveTenant::class, $middleware);
            }
            // Around the session, whose cookie it takes off the response.
            $kernel->prependToMiddlewarePriority(KeepBrowserSession::class);
            // Around ResolveTenant, which refuses bad tokens itself in tenant mode.
            $kernel->addToMiddlewarePriorityBefore(ResolveTenant::class, LimitRefusedTokens::class);
        });
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'escalated');
        $this->registerTranslations();

        $this->registerPublishing();
        $this->registerCoreRoutes();
        $this->registerCommands();
        $this->registerSchedule();
        $this->registerEvents();
        $this->loadPlugins();
        $this->bootPluginBridge();

        if ($this->uiEnabled()) {
            $this->registerUiRoutes();
            $this->shareInertiaData();
            $this->renderErrorsAsInertiaPages();
        }

        $this->registerNewsletterRoutes();
    }

    /**
     * Answer an Inertia visit to an Escalated route that ends in 403, 404,
     * 419, 429, 500 or 503 with the shared Escalated/Error page instead of the
     * host's HTML error page (see InertiaErrorPage for what it leaves alone).
     */
    protected function renderErrorsAsInertiaPages(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler): void {
            if (method_exists($handler, 'renderable')) {
                $handler->renderable(fn (\Throwable $e, $request) => (new InertiaErrorPage)($e, $request));
            }
        });
    }

    /**
     * Schedule the package's recurring commands when
     * escalated.scheduling.auto_register is on, so the host does not have to
     * list them itself.
     *
     * The config is read when the Schedule is built (by schedule:run or
     * schedule:list), not at boot.
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! config('escalated.scheduling.auto_register', false)) {
                return;
            }

            foreach (RecurringCommands::all() as $entry) {
                $event = $schedule->command(RecurringCommands::scheduled($entry))->{$entry['frequency']}();

                // Both guards use the cache's locks, so they hold across
                // servers when the servers share a cache store.
                if ($entry['without_overlapping']) {
                    $event->withoutOverlapping($entry['overlap_lock_minutes'])->onOneServer();
                }
            }
        });
    }

    /**
     * Register newsletter admin, public tracking, and ESP webhook routes.
     *
     * Routes are always registered so the configured middleware
     * (EnsureNewslettersEnabled) can return 404 per-request when the feature
     * flag is off. Admin routes still require the existing EnsureIsAdmin
     * middleware; tracking and webhook routes are public.
     */
    protected function registerNewsletterRoutes(): void
    {
        if (! config('escalated.enable_newsletters', false)) {
            return;
        }

        Route::middleware(array_merge(['web'], $this->tenantMiddleware(), [EnsureIsAdmin::class, RequireTwoFactor::class, CheckPermission::class.':newsletters.manage']))
            ->prefix('admin/newsletters')
            ->name('escalated.admin.newsletters.')
            ->group(__DIR__.'/../routes/newsletter-admin.php');

        Route::middleware(array_merge(['web'], $this->tenantMiddleware()))
            ->prefix('escalated/n')
            ->name('escalated.newsletters.public.')
            ->group(__DIR__.'/../routes/newsletter-public.php');

        Route::middleware(array_merge(['api'], $this->tenantMiddleware()))
            ->prefix('escalated/webhooks/newsletter')
            ->group(__DIR__.'/../routes/newsletter-webhooks.php');
    }

    /**
     * Whether the built-in UI layer is active.
     */
    protected function uiEnabled(): bool
    {
        return config('escalated.ui.enabled', true)
            && class_exists(Inertia::class);
    }

    /**
     * Register the `escalated` translation namespace.
     *
     * Resolution order (lowest to highest precedence):
     *   1. Central package at vendor/escalated-dev/locale/locales — canonical source.
     *   2. Plugin-shipped overrides at lang/vendor/escalated/{locale}/{group}.php
     *      (Laravel's namespace-override convention; loaded automatically by
     *      \Illuminate\Translation\FileLoader::loadNamespaceOverrides via addPath).
     *   3. Host-app overrides at the application's lang/vendor/escalated/{locale}/...
     *      directory — already supported by Laravel because the framework registers
     *      the app's lang path on the file loader by default. Apps populate this via
     *      `php artisan vendor:publish --tag=escalated-lang`.
     *
     * The pre-1.3 behavior loaded everything from `resources/lang` of this package.
     * That directory is retained as a fallback so dev environments keep working
     * before `composer install` has pulled the central package.
     */
    protected function registerTranslations(): void
    {
        $fallbackPath = __DIR__.'/../resources/lang';

        // PHP fallback (snake_case keys) is always registered as the namespace
        // hint so Laravel's FileLoader can resolve groups we don't pre-populate
        // (enums, notifications, emails, messages, validation) and so dev
        // environments without composer-installed deps still work.
        $this->loadTranslationsFrom($fallbackPath, 'escalated');
        $this->loadJsonTranslationsFrom($fallbackPath);

        // Bridge selected groups from the central locale package via
        // Translator::addLines so namespaced lookups resolve against the
        // central JSON instead of the package's own commands.php fallback.
        // Only groups that have been migrated to camelCase parity with the
        // central package are pre-populated; others continue to load from
        // the PHP fallback above.
        $centralLocalesPath = $this->resolveCentralLocalesPath();
        if ($centralLocalesPath !== null) {
            $this->callAfterResolving('translator', function ($translator) use ($centralLocalesPath) {
                $this->bridgeCentralGroups($translator, $centralLocalesPath, ['commands']);
            });
        }

        // Plugin-shipped overrides. Files live under lang/vendor/escalated/{locale}/...
        // following Laravel's published-vendor-translations convention so the framework
        // discovers them through FileLoader::loadNamespaceOverrides().
        $pluginOverrideRoot = __DIR__.'/../lang';

        if (is_dir($pluginOverrideRoot.'/vendor/escalated')) {
            $this->callAfterResolving('translator', function ($translator) use ($pluginOverrideRoot) {
                $loader = $translator->getLoader();
                $loader->addPath($pluginOverrideRoot);
                $loader->addJsonPath($pluginOverrideRoot.'/vendor/escalated');
            });
        }
    }

    /**
     * Locate the central `escalated-dev/locale` package's `locales/` directory.
     * Production: composer installs the dep into the host app's vendor/. Tests
     * and dev: the dep lives under this package's own vendor/. Try both.
     */
    protected function resolveCentralLocalesPath(): ?string
    {
        $candidates = [
            base_path('vendor/escalated-dev/locale/locales'),
            __DIR__.'/../vendor/escalated-dev/locale/locales',
        ];

        foreach ($candidates as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Inject selected top-level groups from each `<locale>.json` in the central
     * locale package into the translator's loaded array under the `escalated`
     * namespace. After this runs, `__('escalated::<group>.<key>')` resolves
     * against the central JSON for any group listed in `$groups`.
     *
     * @param  array<int, string>  $groups
     */
    protected function bridgeCentralGroups(Translator $translator, string $centralLocalesPath, array $groups): void
    {
        $files = glob($centralLocalesPath.'/*.json') ?: [];

        foreach ($files as $file) {
            $locale = basename($file, '.json');
            $raw = @file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $data = json_decode($raw, true);
            if (! is_array($data)) {
                continue;
            }

            foreach ($groups as $group) {
                if (! isset($data[$group]) || ! is_array($data[$group])) {
                    continue;
                }
                // addLines expects flat keys like "<group>.<dotted-item>".
                $lines = Arr::dot([$group => $data[$group]]);

                // Central JSON uses {placeholder} syntax (matches the Vue
                // frontend's t() helper); Laravel's makeReplacements expects
                // :placeholder. Rewrite on the way in so call sites stay
                // idiomatic Laravel.
                foreach ($lines as $key => $value) {
                    if (is_string($value)) {
                        $lines[$key] = preg_replace('/\{(\w+)\}/', ':$1', $value);
                    }
                }

                $translator->addLines($lines, $locale, 'escalated');
            }
        }
    }

    protected function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/escalated.php' => config_path('escalated.php'),
        ], 'escalated-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'escalated-migrations');

        // Frontend assets are provided by the @escalated-dev/escalated npm package.
        // Users install via: npm install @escalated-dev/escalated
        // Then resolve pages in their Inertia setup from node_modules.

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/escalated'),
        ], 'escalated-views');

        $centralPath = base_path('vendor/escalated-dev/locale/locales');
        $langSource = is_dir($centralPath) ? $centralPath : __DIR__.'/../resources/lang';

        $this->publishes([
            $langSource => $this->app->langPath('vendor/escalated'),
        ], 'escalated-lang');
    }

    /**
     * Register routes that work without a UI: API, inbound email, plugin endpoints/webhooks.
     */
    protected function registerCoreRoutes(): void
    {
        if (! config('escalated.routes.enabled', true)) {
            return;
        }

        $this->loadTenantRoutesFrom(__DIR__.'/../routes/attachments.php');

        // Slack inbound webhook (signature-authenticated); only while Slack is on.
        if (config('escalated.slack.enabled', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/slack.php');
        }

        // Single sign-on; every route answers 404 while escalated.access.sso is off.
        $this->loadTenantRoutesFrom(__DIR__.'/../routes/sso.php');

        // MCP server; every request answers 404 until an admin turns it on.
        $this->loadTenantRoutesFrom(__DIR__.'/../routes/mcp.php');

        // REST API routes (token auth, no session)
        if (config('escalated.api.enabled', false)) {
            $this->loadTenantRoutesFrom(__DIR__.'/../routes/api.php');
            if (config('escalated.mobile_api.enabled', true)) {
                $this->loadTenantRoutesFrom(__DIR__.'/../routes/mobile-api.php');
            }
            $this->registerApiTokenRoutes();
        }

        // Plugin admin routes
        if (config('escalated.plugins.enabled', true)) {
            $this->loadTenantRoutesFrom(__DIR__.'/../routes/plugins.php');
        }

        // Inbound email webhook routes (no auth required)
        if (config('escalated.inbound_email.enabled', false)) {
            $this->loadTenantRoutesFrom(__DIR__.'/../routes/inbound.php');
        }

        // Broadcasting channel authorization routes
        if (config('escalated.broadcasting.enabled', false)) {
            require __DIR__.'/../routes/channels.php';
        }

        // Widget routes (public, rate-limited). The widget_enabled setting
        // still switches them at runtime while this is on.
        if (config('escalated.widget.enabled', true)) {
            $this->loadTenantRoutesFrom(__DIR__.'/../routes/widget.php');
        }

        // Cloud -> site webhook receiver (signature-authenticated). The route
        // file registers it only once escalated.hosted.signing_secret is set.
        $this->loadTenantRoutesFrom(__DIR__.'/../routes/cloud.php');
    }

    protected function loadTenantRoutesFrom(string $path): void
    {
        if (! $this->app->routesAreCached()) {
            Route::middleware($this->tenantMiddleware())->group($path);
        }
    }

    protected function tenantMiddleware(): array
    {
        return array_merge(config('escalated.tenancy.middleware', []), [ResolveTenant::class]);
    }

    /**
     * Register Inertia-backed web routes (agent, admin, customer, guest).
     */
    protected function registerUiRoutes(): void
    {
        if (! config('escalated.routes.enabled', true)) {
            return;
        }

        $this->loadTenantRoutesFrom(__DIR__.'/../routes/agent.php');
        $this->loadTenantRoutesFrom(__DIR__.'/../routes/admin.php');
        $this->loadTenantRoutesFrom(__DIR__.'/../routes/customer.php');

        // Public guest portal. The guest_tickets_enabled setting still
        // switches it at runtime while this is on.
        if (config('escalated.guest.routes_enabled', true)) {
            $this->loadTenantRoutesFrom(__DIR__.'/../routes/guest.php');
        }
    }

    protected function registerApiTokenRoutes(): void
    {
        $middleware = EmbedConfig::adminMiddleware(
            [EnsureIsAdmin::class, RequireTwoFactor::class, EnforceRoutePermissions::class],
            $this->tenantMiddleware(),
        );

        Route::middleware($middleware)
            ->prefix(EmbedConfig::adminPrefix())
            ->group(function () {
                Route::get('/api-tokens', [ApiTokenController::class, 'index'])->name('escalated.admin.api-tokens.index');
                Route::post('/api-tokens', [ApiTokenController::class, 'store'])->name('escalated.admin.api-tokens.store');
                Route::patch('/api-tokens/{id}', [ApiTokenController::class, 'update'])->name('escalated.admin.api-tokens.update');
                Route::delete('/api-tokens/{id}', [ApiTokenController::class, 'destroy'])->name('escalated.admin.api-tokens.destroy');
            });
    }

    protected function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            AssignLegacyTenantCommand::class,
            AssignRoleCommand::class,
            ResetTwoFactorCommand::class,
            ProvisionTenantCommand::class,
            RetryTenantJobsCommand::class,
            RetryTenantBatchCommand::class,
            RunTenantCommand::class,
            InstallCommand::class,
            PluginCommand::class,
            PluginInstallCommand::class,
            RunPluginCronCommand::class,
            CheckSlaCommand::class,
            EvaluateEscalationsCommand::class,
            CloseResolvedCommand::class,
            PurgeActivitiesCommand::class,
            PollImapCommand::class,
            RunAutomationsCommand::class,
            PurgeExpiredDataCommand::class,
            PrivatizeAttachmentsCommand::class,
            ImportCommand::class,
            WakeSnoozedTicketsCommand::class,
            CloseIdleChatsCommand::class,
            CleanupAbandonedChatsCommand::class,
            ProcessDelayedActionsCommand::class,
            ProcessSlackInboxCommand::class,
            DispatchNewslettersCommand::class,
        ]);
    }

    protected function bootPluginBridge(): void
    {
        if (! config('escalated.plugins.enabled', true) || app(TenantContext::class)->enabled()) {
            return;
        }

        try {
            $bridge = $this->app->make(PluginBridge::class);
            $bridge->boot();
        } catch (\Throwable $e) {
            // Bridge failures must not break the application.
            Log::warning('Escalated: Plugin bridge boot failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function loadPlugins(): void
    {
        if (! config('escalated.plugins.enabled', true) || app(TenantContext::class)->enabled()) {
            return;
        }

        try {
            $pluginService = $this->app->make(PluginService::class);
            $pluginService->loadActivePlugins();
        } catch (\Throwable $e) {
            // Plugins table may not exist yet or directory issues
            Log::debug('Escalated: Could not load plugins', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function shareInertiaData(): void
    {
        if (! class_exists(Inertia::class)) {
            return;
        }

        Inertia::share('escalated', function () {
            if (app(TenantContext::class)->enabled() && app(TenantContext::class)->current() === null) {
                // Shared Inertia data also runs on the host's unrelated pages.
                return ['prefix' => config('escalated.routes.prefix', 'support'), 'is_agent' => false, 'is_admin' => false, 'permissions' => []];
            }
            $user = $this->app['auth']->user();

            $data = [
                'prefix' => config('escalated.routes.prefix', 'support'),
                'broadcasting' => ['channel_prefix' => TenantBroadcast::prefix()],
                'is_agent' => $user ? StaffAccess::isAgent($user) : false,
                'is_admin' => $user ? StaffAccess::isAdmin($user) : false,
                'permissions' => $this->sharedPermissions($user),
                'features' => [
                    'newsletters' => (bool) config('escalated.enable_newsletters', false),
                    ...AccessFeatures::shared(),
                ],
                'two_factor_required' => $user && TwoFactorService::required() && StaffAccess::isStaff($user)
                    && ! TwoFactorService::confirmedFor($user),
            ];

            // Share guest tickets setting for frontend (check table exists first)
            try {
                if (Escalated::schema()->hasTable(Escalated::table('settings'))) {
                    $data['guest_tickets_enabled'] = EscalatedSettings::guestTicketsEnabled();
                    $data['show_powered_by'] = EscalatedSettings::getBool('show_powered_by', true);
                    $data['knowledge_base_enabled'] = EscalatedSettings::knowledgeBaseEnabled();
                    $data['knowledge_base_public'] = EscalatedSettings::knowledgeBasePublic();
                    $data['knowledge_base_feedback_enabled'] = EscalatedSettings::knowledgeBaseFeedbackEnabled();
                    $data['chat_enabled'] = EscalatedSettings::getBool('chat_enabled', false);
                }
            } catch (\Throwable) {
                // Settings table may not exist yet
            }

            // Share agent type (full/light) for light agent restrictions
            if ($user) {
                try {
                    if (Escalated::schema()->hasTable(Escalated::table('agent_profiles'))) {
                        $profile = AgentProfile::where('user_id', $user->getKey())->first();
                        $data['agent_type'] = $profile?->agent_type ?? 'full';
                        if ($data['is_agent']) {
                            $data['agent_status'] = $profile?->chat_status?->value ?? ChatStatus::Offline->value;
                            $data['agent_statuses'] = AgentStatus::values();
                        }
                    }
                } catch (\Throwable) {
                    // Agent profiles table may not exist yet
                }
            }

            // The agent panel's live chats: the agent's own and the queue.
            // Like the chat routes: not before the second factor, nor without
            // ticket.view. The two-factor pages carry these props too.
            if ($user && $data['is_agent'] && ($data['chat_enabled'] ?? false)
                && array_intersect(['*', 'ticket.view'], $data['permissions']) !== []) {
                try {
                    if (RequireTwoFactor::pending(request(), $user) === null) {
                        $data['active_chats'] = AgentChats::active($user);
                        $data['chat_queue'] = AgentChats::waiting($user);
                    }
                } catch (\Throwable) {
                    // The chat sessions table may not exist yet
                }
            }

            // Embedding the admin in the host's admin panel (optional; ADR
            // 2026-11-05). Neither key exists while it is off.
            if (EmbedConfig::enabled()) {
                $data['embed'] = EmbedConfig::shared(request());
                $data['navigation'] = AdminNavigation::for($user, request());
            }

            // The notifications bell (agents only, while in-app delivery is on).
            if ($user && $data['is_agent']) {
                try {
                    $feed = $this->app->make(AgentNotificationFeed::class);
                    if ($feed->available($user)) {
                        $data['notifications'] = ['unread_count' => $feed->unreadCount($user)];
                    }
                } catch (\Throwable) {
                    // The notifications table may not exist yet
                }
            }

            // The agent's browser extensions page, linked from the agent
            // rail. Only shared while the page exists (the staff API is on),
            // so the shared frontend never links to a missing page.
            if ($user && $data['is_agent'] && Route::has('escalated.agent.extensions.index')) {
                $data['browser_extensions_url'] = route('escalated.agent.extensions.index');
            }

            // The agent's "Connect an AI assistant" page, linked from the
            // agent rail while an admin has MCP turned on.
            if ($user && $data['is_agent'] && Route::has('escalated.agent.mcp.index') && McpSettings::enabled()) {
                $data['mcp_connect_url'] = route('escalated.agent.mcp.index');
            }

            // Share plugin UI extensions if plugins are enabled
            if (config('escalated.plugins.enabled', true)) {
                try {
                    // The shape usePluginExtensions() reads (plugin contract).
                    $data['plugins'] = $this->app->make(PluginUIService::class)->sharedExtensions($user) ?: new \stdClass;
                } catch (\Throwable) {
                    // Plugin UI service may not be available
                }
            }

            return $data;
        });
    }

    /**
     * The permission slugs the shared frontend checks. While roles &
     * permissions is off the gates decide everything, so staff get `*`.
     *
     * @return list<string>
     */
    protected function sharedPermissions(mixed $user): array
    {
        if (! $user) {
            return [];
        }

        if (! AccessFeatures::rolesPermissions()) {
            return StaffAccess::isStaff($user) ? ['*'] : [];
        }

        return CheckPermission::userPermissions($user->getKey());
    }

    protected function registerEvents(): void
    {
        // Every login (and logout) has to pass the two-factor challenge afresh.
        Event::listen([Login::class, Logout::class], function () {
            if ($this->app->bound('session.store')) {
                TwoFactorSession::forget($this->app['session.store']);
            }
        });
        Event::listen(PasswordReset::class, Listeners\DeleteMobileTokens::class);
        // By name: calling the model's updated() would boot it this early.
        Event::listen('eloquent.updated: '.ltrim(Escalated::userModel(), '\\'), [Listeners\DeleteMobileTokens::class, 'userUpdated']);
        Event::listen(RequestHandled::class, [WidgetCors::class, 'decorateEarlyResponse']);
        if (config('escalated.api.enabled', false)) {
            Event::listen(RequestHandled::class, [DenyFraming::class, 'decorateEarlyResponse']);
        }
        // Only while the admin is embedded (ADR 2026-11-05): iframe framing headers.
        if (EmbedConfig::enabled()) {
            Event::listen(RequestHandled::class, [EmbedConfig::class, 'decorateResponse']);
        }
        Event::listen(Events\TicketCreated::class, Listeners\SendNewTicketNotifications::class);
        Event::listen(Events\TicketCreated::class, Listeners\AutoAssignTicket::class);
        Event::listen(Events\TicketCreated::class, Listeners\AttachSlaPolicy::class);
        Event::listen(Events\DepartmentChanged::class, Listeners\ReselectSlaPolicy::class);

        Event::listen(Events\ReplyCreated::class, Listeners\SendReplyNotifications::class);
        Event::listen(Events\ReplyCreated::class, Listeners\RecordFirstResponse::class);

        Event::listen(Events\TicketAssigned::class, Listeners\SendAssignmentNotification::class);

        Event::listen(Events\TicketStatusChanged::class, Listeners\LogTicketStatusChange::class);
        Event::listen(Events\TicketStatusChanged::class, Listeners\SendStatusChangeNotification::class);

        Event::listen(Events\SlaBreached::class, Listeners\SendSlaBreachNotification::class);
        Event::listen(Events\SlaWarning::class, [Listeners\SendInAppAgentNotifications::class, 'slaWarning']);
        Event::listen(Events\ChatTransferred::class, [Listeners\SendInAppAgentNotifications::class, 'chatTransferred']);
        Event::listen(NotificationSent::class, Listeners\BroadcastAgentNotification::class);

        Event::listen(Events\TicketEscalated::class, Listeners\SendEscalationNotification::class);

        Event::listen(Events\TicketCustomActionTriggered::class, Listeners\RecordCustomActionInternalNote::class);

        // Webhook dispatch for all events
        $webhookEvents = [
            Events\TicketCreated::class,
            Events\TicketUpdated::class,
            Events\TicketStatusChanged::class,
            Events\TicketResolved::class,
            Events\TicketClosed::class,
            Events\TicketReopened::class,
            Events\TicketAssigned::class,
            Events\TicketUnassigned::class,
            Events\TicketEscalated::class,
            Events\TicketPriorityChanged::class,
            Events\DepartmentChanged::class,
            Events\ReplyCreated::class,
            Events\InternalNoteAdded::class,
            Events\SlaBreached::class,
            Events\SlaWarning::class,
            Events\TagAddedToTicket::class,
            Events\TagRemovedFromTicket::class,
            Events\ChatStarted::class,
            Events\ChatAssigned::class,
            Events\ChatTransferred::class,
            Events\ChatMessage::class,
            Events\ChatEnded::class,
        ];

        foreach ($webhookEvents as $event) {
            Event::listen($event, Listeners\DispatchWebhook::class);
            // The same canonical events go to active plugins' actions.
            Event::listen($event, Listeners\DeliverPluginActions::class);
        }

        // Cancel pending delayed actions when a ticket is resolved or closed
        Event::listen(Events\TicketStatusChanged::class, Listeners\CancelDelayedActionsOnClose::class);

        // Workflow engine for all ticket and chat events
        $workflowEvents = [
            Events\TicketCreated::class,
            Events\TicketUpdated::class,
            Events\ReplyCreated::class,
            Events\InternalNoteAdded::class,
            Events\TicketStatusChanged::class,
            Events\TicketAssigned::class,
            Events\TicketUnassigned::class,
            Events\TicketPriorityChanged::class,
            Events\DepartmentChanged::class,
            Events\TagAddedToTicket::class,
            Events\TagRemovedFromTicket::class,
            Events\TicketEscalated::class,
            Events\SlaBreached::class,
            Events\SlaWarning::class,
            Events\ChatStarted::class,
            Events\ChatAssigned::class,
            Events\ChatTransferred::class,
            Events\ChatMessage::class,
            Events\ChatEnded::class,
        ];

        foreach ($workflowEvents as $event) {
            Event::listen($event, Listeners\ProcessWorkflows::class);
        }
    }
}

<?php

namespace Escalated\Laravel\Bridge;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Http\Middleware\EnsureIsAdmin;
use Escalated\Laravel\Http\Middleware\RequireTwoFactor;
use Escalated\Laravel\Support\EmbedConfig;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * Reads plugin manifests returned by the runtime and registers Laravel routes.
 *
 * Three route categories are generated per plugin, all on the plugin's slug
 * (domain-model/plugin-contract.md, Identity), never its raw name:
 *
 *  - Pages      → Inertia routes:  admin/plugins/{slug}/{route}
 *  - Endpoints  → API routes:       api/plugins/{slug}/{path}
 *  - Webhooks   → Public routes:   webhooks/plugins/{slug}/{path}
 *
 * All routes are registered lazily after the manifest exchange during bridge boot,
 * for every installed plugin; each answers 404 while its plugin is inactive, so
 * activating or deactivating one takes effect without re-registering routes.
 */
class RouteRegistrar
{
    public function __construct(
        private readonly PluginBridge $bridge,
        private readonly EscalatedUiRenderer $renderer,
    ) {}

    /**
     * Register routes for all plugins described in the manifest.
     *
     * @param  array  $manifests  Keyed by plugin name, each containing pages/endpoints/webhooks arrays.
     */
    public function registerAll(array $manifests): void
    {
        // Two plugins with one slug would answer on each other's URLs: a
        // configuration error (plugin contract, Identity). Mount neither.
        $bySlug = [];
        foreach (array_keys($manifests) as $pluginName) {
            $bySlug[SdkPluginActivation::slug((string) $pluginName)][] = (string) $pluginName;
        }

        foreach ($manifests as $pluginName => $manifest) {
            $names = $bySlug[SdkPluginActivation::slug((string) $pluginName)];
            if (count($names) > 1) {
                if ($names[0] === (string) $pluginName) {
                    Log::error('Escalated PluginBridge: plugins '.implode(' and ', $names)
                        .' share the slug '.SdkPluginActivation::slug((string) $pluginName).'; neither is mounted');
                }

                continue;
            }

            $this->registerPlugin((string) $pluginName, $manifest);
        }
    }

    /**
     * Register routes for a single plugin.
     */
    public function registerPlugin(string $pluginName, array $manifest): void
    {
        app(TenantContext::class)->assertPluginRuntimeSupported();
        $prefix = config('escalated.routes.prefix', 'support');
        $slug = SdkPluginActivation::slug($pluginName);

        $this->registerPages($pluginName, $slug, $manifest['pages'] ?? [], $prefix);
        $this->registerEndpoints($pluginName, $slug, $manifest['endpoints'] ?? [], $prefix);
        $this->registerWebhooks($pluginName, $slug, $manifest['webhooks'] ?? [], $prefix);
    }

    // -------------------------------------------------------------------------
    // Pages — Inertia routes
    // -------------------------------------------------------------------------

    /**
     * Register plugin admin page routes.
     *
     * Each page in the manifest becomes an Inertia route:
     *   GET {prefix}/admin/plugins/{slug}/{route}
     *   name: escalated.plugin.{slug}.page.{route, "/" replaced by "--"}
     *
     * The route renders the generic Escalated/Plugin/Page Inertia component,
     * passing the plugin name, component name, and initial props fetched from
     * the plugin's own endpoint.
     */
    private function registerPages(string $pluginName, string $slug, array $pages, string $prefix): void
    {
        if (empty($pages)) {
            return;
        }

        // Beside the admin: `{prefix}/admin/plugins/...`, or under the host's
        // prefix and middleware while the admin is embedded (ADR 2026-11-05).
        $middleware = EmbedConfig::adminMiddleware([EnsureIsAdmin::class, RequireTwoFactor::class]);
        $base = EmbedConfig::enabled() ? EmbedConfig::prefix() : "{$prefix}/admin";

        Route::middleware($middleware)
            ->prefix("{$base}/plugins/{$slug}")
            ->group(function () use ($pluginName, $slug, $pages) {
                foreach ($pages as $page) {
                    $route = ltrim($page['route'] ?? '', '/');
                    $component = $page['component'] ?? '';
                    $layout = $page['layout'] ?? 'admin';
                    $capability = $page['capability'] ?? null;

                    if (empty($route) || empty($component)) {
                        Log::warning('Escalated PluginBridge: skipping page with missing route or component', [
                            'plugin' => $pluginName,
                            'page' => $page,
                        ]);

                        continue;
                    }

                    $routeName = "escalated.plugin.{$slug}.page.".str_replace('/', '--', $route);

                    Route::get($route, function () use ($pluginName, $component, $layout, $capability) {
                        // Inactive plugins have no pages.
                        abort_unless(SdkPluginActivation::isActive($pluginName), 404);

                        if ($capability !== null) {
                            abort_unless(
                                auth()->check() && auth()->user()->can($capability),
                                403
                            );
                        }

                        // Fetch initial props from the plugin's GET /settings-style endpoint.
                        // We attempt a best-effort props fetch; on failure we pass empty props.
                        $props = [];
                        try {
                            $props = $this->bridge->callEndpoint($pluginName, 'GET', '/'.$component, []);
                        } catch (\Throwable) {
                            // No matching endpoint for this page — props remain empty.
                        }

                        return $this->renderer->render('Escalated/Plugin/Page', [
                            'plugin' => $pluginName,
                            'component' => $component,
                            'layout' => $layout,
                            'props' => $props,
                        ]);
                    })->name($routeName);
                }
            });
    }

    // -------------------------------------------------------------------------
    // Endpoints — API routes
    // -------------------------------------------------------------------------

    /**
     * Register plugin data endpoint routes.
     *
     * Each endpoint key is "{METHOD} {path}", e.g. "GET /settings".
     * Generates:  {METHOD} {prefix}/api/plugins/{slug}{path}
     */
    private function registerEndpoints(string $pluginName, string $slug, array $endpoints, string $prefix): void
    {
        if (empty($endpoints)) {
            return;
        }

        $middleware = array_merge(
            config('escalated.routes.admin_middleware', ['web', 'auth']),
            [EnsureIsAdmin::class, RequireTwoFactor::class]
        );

        Route::middleware($middleware)
            ->prefix("{$prefix}/api/plugins/{$slug}")
            ->group(function () use ($pluginName, $slug, $endpoints) {
                foreach ($endpoints as $signature => $definition) {
                    [$httpMethod, $path] = $this->routeDefinition($signature, $definition);

                    if ($httpMethod === null) {
                        continue;
                    }

                    $capability = $definition['capability'] ?? null;
                    $routeName = "escalated.plugin.{$slug}.endpoint.".strtolower($httpMethod).str_replace('/', '.', $path);

                    Route::match(
                        [strtolower($httpMethod)],
                        $this->laravelUri($path),
                        function (Request $request) use ($pluginName, $httpMethod, $path, $capability) {
                            abort_unless(SdkPluginActivation::isActive($pluginName), 404);

                            if ($capability !== null) {
                                abort_unless(
                                    auth()->check() && auth()->user()->can($capability),
                                    403
                                );
                            }

                            $result = $this->bridge->callEndpoint(
                                $pluginName,
                                $httpMethod,
                                $path,
                                PluginHttp::request($request)
                            );

                            return PluginHttp::response($result);
                        }
                    )->name($routeName);
                }
            });
    }

    // -------------------------------------------------------------------------
    // Webhooks — public routes (no auth)
    // -------------------------------------------------------------------------

    /**
     * Register plugin webhook routes.
     *
     * Webhooks are public routes (no auth). Signature verification is the
     * plugin's responsibility within its handler.
     *
     * Generates:  {METHOD} {prefix}/webhooks/plugins/{slug}{path}
     */
    private function registerWebhooks(string $pluginName, string $slug, array $webhooks, string $prefix): void
    {
        if (empty($webhooks)) {
            return;
        }

        Route::middleware(['api'])
            ->prefix("{$prefix}/webhooks/plugins/{$slug}")
            ->group(function () use ($pluginName, $slug, $webhooks) {
                foreach ($webhooks as $signature => $definition) {
                    [$httpMethod, $path] = $this->routeDefinition($signature, $definition);

                    if ($httpMethod === null) {
                        continue;
                    }

                    $routeName = "escalated.plugin.{$slug}.webhook.".strtolower($httpMethod).str_replace('/', '.', $path);

                    Route::match(
                        [strtolower($httpMethod)],
                        $this->laravelUri($path),
                        function (Request $request) use ($pluginName, $httpMethod, $path) {
                            abort_unless(SdkPluginActivation::isActive($pluginName), 404);

                            $transport = PluginHttp::request($request);
                            $result = $this->bridge->callWebhook(
                                $pluginName,
                                $httpMethod,
                                $path,
                                $transport['body'],
                                $transport['headers'],
                                $transport
                            );

                            return PluginHttp::response($result);
                        }
                    )->name($routeName);
                }
            });
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * SDK manifests declare Express-style `:param` segments; Laravel matches
     * `{param}`. The manifest path is still what the runtime dispatches on.
     */
    private function laravelUri(string $path): string
    {
        return ltrim(preg_replace('#(?<=/):([A-Za-z_][A-Za-z0-9_]*)(?=/|$)#', '{$1}', $path), '/');
    }

    /**
     * Parse an endpoint signature like "GET /settings" into [method, path].
     *
     * @return array{string|null, string}
     */
    private function routeDefinition(int|string $key, mixed $definition): array
    {
        // SDK manifests contain arrays of {method, path, capability}; older
        // bridges used a map keyed by "METHOD /path". Accept both formats.
        if (is_array($definition) && isset($definition['method'], $definition['path'])
            && is_string($definition['method']) && is_string($definition['path'])) {
            return $this->parseSignature($definition['method'].' '.$definition['path']);
        }

        return is_string($key) ? $this->parseSignature($key) : [null, '/'];
    }

    private function parseSignature(string $signature): array
    {
        $parts = explode(' ', trim($signature), 2);

        if (count($parts) !== 2) {
            Log::warning("Escalated PluginBridge: could not parse endpoint signature '{$signature}'");

            return [null, '/'];
        }

        $method = strtoupper($parts[0]);
        $path = $parts[1];

        $valid = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'];

        if (! in_array($method, $valid, true)) {
            Log::warning("Escalated PluginBridge: unsupported HTTP method '{$method}' in '{$signature}'");

            return [null, $path];
        }

        if (! str_starts_with($path, '/') || preg_match('/[\x00-\x20\x7f?#\\\\]/', $path)
            || in_array('..', explode('/', $path), true)) {
            return [null, '/'];
        }

        return [$method, $path];
    }
}

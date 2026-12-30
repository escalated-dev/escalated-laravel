<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Exceptions\UnknownPluginException;
use Escalated\Laravel\Services\PluginService;
use Escalated\Laravel\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class PluginController extends Controller
{
    protected PluginService $pluginService;

    public function __construct(PluginService $pluginService, protected EscalatedUiRenderer $renderer)
    {
        $this->pluginService = $pluginService;
        $this->middleware(function ($request, $next) {
            app(TenantContext::class)->assertPlatformAdmin($request->user());

            return $next($request);
        });
    }

    /**
     * Display a listing of plugins.
     */
    public function index()
    {
        $plugins = $this->pluginService->getAllPlugins();

        return $this->renderer->render('Escalated/Admin/Plugins/Index', [
            'plugins' => $plugins,
            // Uploads carry no signature to check against a configured key.
            'can_upload' => ! config('escalated.marketplace.public_key_path'),
        ]);
    }

    /**
     * Upload a new plugin.
     */
    public function upload(Request $request)
    {
        $request->validate([
            'plugin' => 'required|file|mimes:zip|max:51200',
        ]);

        try {
            $result = $this->pluginService->uploadPlugin($request->file('plugin'));

            return redirect()->route('escalated.admin.plugins.index')
                ->with('success', 'Plugin uploaded successfully. You can now activate it.');
        } catch (\Exception $e) {
            Log::error('Escalated: Plugin upload failed', [
                'error' => $e->getMessage(),
                'file' => $request->file('plugin')?->getClientOriginalName(),
            ]);

            return redirect()->back()
                ->with('error', 'Failed to upload plugin: '.$e->getMessage());
        }
    }

    /**
     * Activate a plugin.
     */
    public function activate(Request $request, string $slug)
    {
        try {
            $this->pluginService->activatePlugin($slug);

            return $this->toIndex()->with('success', 'Plugin activated successfully.');
        } catch (UnknownPluginException $e) {
            return $this->unknown($request, $e);
        } catch (\Exception $e) {
            Log::error('Escalated: Plugin activation failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return $this->toIndex()->with('error', 'Failed to activate plugin: '.$e->getMessage());
        }
    }

    /**
     * Deactivate a plugin.
     */
    public function deactivate(Request $request, string $slug)
    {
        try {
            $this->pluginService->deactivatePlugin($slug);

            return $this->toIndex()->with('success', 'Plugin deactivated successfully.');
        } catch (UnknownPluginException $e) {
            return $this->unknown($request, $e);
        } catch (\Exception $e) {
            Log::error('Escalated: Plugin deactivation failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return $this->toIndex()->with('error', 'Failed to deactivate plugin: '.$e->getMessage());
        }
    }

    /**
     * Delete a plugin.
     */
    public function destroy(string $slug)
    {
        try {
            // Check if plugin is composer-sourced before attempting delete
            $allPlugins = $this->pluginService->getAllPlugins();
            $plugin = collect($allPlugins)->firstWhere('slug', $slug);

            if ($plugin && $plugin['source'] === 'composer') {
                return redirect()->back()
                    ->with('error', 'Composer plugins cannot be deleted. Remove the package via Composer instead.');
            }

            $this->pluginService->deletePlugin($slug);

            return redirect()->back()
                ->with('success', 'Plugin deleted successfully.');
        } catch (\Exception $e) {
            Log::error('Escalated: Plugin deletion failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', 'Failed to delete plugin: '.$e->getMessage());
        }
    }

    /**
     * Plugin transitions answer with a 303 to the index (the Inertia protocol).
     */
    private function toIndex(): RedirectResponse
    {
        return redirect()->route('escalated.admin.plugins.index', [], 303);
    }

    /**
     * An unknown slug: an `error` flash, or a 404 for a JSON request.
     */
    private function unknown(Request $request, UnknownPluginException $e): RedirectResponse
    {
        abort_if($request->expectsJson() && ! $request->header('X-Inertia'), 404, $e->getMessage());

        return $this->toIndex()->with('error', $e->getMessage());
    }
}

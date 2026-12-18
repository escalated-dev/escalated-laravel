<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Support\McpSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Admin > Settings > MCP: whether agents may connect AI assistants, and what those may do. */
class McpSettingsController extends Controller
{
    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(): mixed
    {
        return $this->renderer->render('Escalated/Admin/Settings/Mcp', [
            'settings' => McpSettings::all(),
            'mcp_url' => McpSettings::endpointUrl(),
            'connect_url' => route('escalated.agent.mcp.index'),
            'update_url' => route('escalated.admin.settings.mcp.update'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            McpSettings::ENABLED => ['required', 'boolean'],
            McpSettings::ALLOW_CUSTOMER_REPLIES => ['required', 'boolean'],
            McpSettings::ALLOW_TICKET_UPDATES => ['required', 'boolean'],
        ]);

        foreach ($validated as $key => $value) {
            EscalatedSettings::set($key, filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        }

        return redirect()->back()->with('success', 'MCP settings updated.');
    }
}

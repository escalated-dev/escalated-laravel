<?php

use Escalated\Laravel\Http\Controllers\Admin\AgentSearchController;
use Escalated\Laravel\Http\Controllers\Admin\AiAssistSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\ArticleCategoryController;
use Escalated\Laravel\Http\Controllers\Admin\ArticleController;
use Escalated\Laravel\Http\Controllers\Admin\AuditLogController;
use Escalated\Laravel\Http\Controllers\Admin\AutomationController;
use Escalated\Laravel\Http\Controllers\Admin\BusinessHoursController;
use Escalated\Laravel\Http\Controllers\Admin\CannedResponseController;
use Escalated\Laravel\Http\Controllers\Admin\CapacityController;
use Escalated\Laravel\Http\Controllers\Admin\ChatController;
use Escalated\Laravel\Http\Controllers\Admin\ChatRoutingRuleController;
use Escalated\Laravel\Http\Controllers\Admin\ChatSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\CsatSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\CustomFieldController;
use Escalated\Laravel\Http\Controllers\Admin\CustomObjectController;
use Escalated\Laravel\Http\Controllers\Admin\DatabaseConnectionController;
use Escalated\Laravel\Http\Controllers\Admin\DataRetentionController;
use Escalated\Laravel\Http\Controllers\Admin\DepartmentController;
use Escalated\Laravel\Http\Controllers\Admin\EmailSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\EscalationRuleController;
use Escalated\Laravel\Http\Controllers\Admin\ImportController;
use Escalated\Laravel\Http\Controllers\Admin\MacroController;
use Escalated\Laravel\Http\Controllers\Admin\McpSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\PublicTicketsSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\ReportController;
use Escalated\Laravel\Http\Controllers\Admin\RoleController;
use Escalated\Laravel\Http\Controllers\Admin\SavedViewController;
use Escalated\Laravel\Http\Controllers\Admin\SettingsController;
use Escalated\Laravel\Http\Controllers\Admin\SideConversationController;
use Escalated\Laravel\Http\Controllers\Admin\SkillController;
use Escalated\Laravel\Http\Controllers\Admin\SlaPolicyController;
use Escalated\Laravel\Http\Controllers\Admin\SsoSettingsController;
use Escalated\Laravel\Http\Controllers\Admin\StatusController;
use Escalated\Laravel\Http\Controllers\Admin\TagController;
use Escalated\Laravel\Http\Controllers\Admin\TicketController;
use Escalated\Laravel\Http\Controllers\Admin\TicketLinkController;
use Escalated\Laravel\Http\Controllers\Admin\TicketMergeController;
use Escalated\Laravel\Http\Controllers\Admin\TicketSubjectController;
use Escalated\Laravel\Http\Controllers\Admin\TwoFactorController;
use Escalated\Laravel\Http\Controllers\Admin\UserController;
use Escalated\Laravel\Http\Controllers\Admin\WebhookController;
use Escalated\Laravel\Http\Controllers\Admin\WorkflowController;
use Escalated\Laravel\Http\Controllers\BulkActionController;
use Escalated\Laravel\Http\Controllers\PresenceController;
use Escalated\Laravel\Http\Controllers\TwoFactorChallengeController;
use Escalated\Laravel\Http\Middleware\EnforceRoutePermissions;
use Escalated\Laravel\Http\Middleware\EnsureFeatureEnabled;
use Escalated\Laravel\Http\Middleware\EnsureIsAdmin;
use Escalated\Laravel\Http\Middleware\EnsureIsStaff;
use Escalated\Laravel\Http\Middleware\RequireTwoFactor;
use Escalated\Laravel\Http\Middleware\ResolveTicketByReference;
use Escalated\Laravel\Support\EmbedConfig;
use Illuminate\Support\Facades\Route;

// Under `{prefix}/admin`, or under the host's prefix and middleware while the
// admin is embedded in the host's admin panel (EmbedConfig; ADR 2026-11-05).
Route::middleware(EmbedConfig::adminMiddleware([EnsureIsAdmin::class, RequireTwoFactor::class, EnforceRoutePermissions::class]))
    ->prefix(EmbedConfig::adminPrefix())
    ->group(function () {
        Route::get('/agents/search', AgentSearchController::class)->name('escalated.admin.agents.search');

        Route::get('/reports', ReportController::class)->name('escalated.admin.reports');

        Route::get('/tickets', [TicketController::class, 'index'])->name('escalated.admin.tickets.index');
        Route::post('/tickets/bulk', BulkActionController::class)->name('escalated.admin.tickets.bulk');
        Route::get('/tickets/merge-search', [TicketMergeController::class, 'search'])->name('escalated.admin.tickets.merge-search');

        Route::middleware(ResolveTicketByReference::class)->group(function () {
            Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('escalated.admin.tickets.show');
            Route::post('/tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('escalated.admin.tickets.reply');
            Route::post('/tickets/{ticket}/note', [TicketController::class, 'note'])->name('escalated.admin.tickets.note');
            Route::post('/tickets/{ticket}/assign', [TicketController::class, 'assign'])->name('escalated.admin.tickets.assign');
            Route::post('/tickets/{ticket}/status', [TicketController::class, 'status'])->name('escalated.admin.tickets.status');
            Route::post('/tickets/{ticket}/priority', [TicketController::class, 'priority'])->name('escalated.admin.tickets.priority');
            Route::post('/tickets/{ticket}/tags', [TicketController::class, 'tags'])->name('escalated.admin.tickets.tags');
            Route::post('/tickets/{ticket}/subjects', [TicketSubjectController::class, 'store'])->name('escalated.admin.tickets.subjects.store');
            Route::delete('/tickets/{ticket}/subjects/{subject}', [TicketSubjectController::class, 'destroy'])->name('escalated.admin.tickets.subjects.destroy');
            Route::post('/tickets/{ticket}/department', [TicketController::class, 'department'])->name('escalated.admin.tickets.department');
            Route::post('/tickets/{ticket}/macro', [TicketController::class, 'applyMacro'])->name('escalated.admin.tickets.macro');
            Route::post('/tickets/{ticket}/follow', [TicketController::class, 'follow'])->name('escalated.admin.tickets.follow');
            Route::post('/tickets/{ticket}/presence', [TicketController::class, 'presence'])->name('escalated.admin.tickets.presence');
            Route::post('/tickets/{ticket}/typing', [PresenceController::class, 'typing'])->name('escalated.admin.tickets.typing');
            Route::post('/tickets/{ticket}/replies/{reply}/pin', [TicketController::class, 'pin'])->name('escalated.admin.tickets.pin');
            Route::post('/tickets/{ticket}/merge', [TicketMergeController::class, 'merge'])->name('escalated.admin.tickets.merge');
            Route::post('/tickets/{ticket}/snooze', [TicketController::class, 'snooze'])->name('escalated.admin.tickets.snooze');
            Route::post('/tickets/{ticket}/unsnooze', [TicketController::class, 'unsnooze'])->name('escalated.admin.tickets.unsnooze');
            Route::post('/tickets/{ticket}/split', [TicketController::class, 'split'])->name('escalated.admin.tickets.split');

            // Ticket Links
            Route::get('/tickets/{ticket}/links', [TicketLinkController::class, 'index'])->name('escalated.admin.tickets.links.index');
            Route::post('/tickets/{ticket}/links', [TicketLinkController::class, 'store'])->name('escalated.admin.tickets.links.store');
            Route::delete('/tickets/{ticket}/links/{link}', [TicketLinkController::class, 'destroy'])->name('escalated.admin.tickets.links.destroy');

            // Side Conversations
            Route::get('/tickets/{ticket}/side-conversations', [SideConversationController::class, 'index'])->name('escalated.admin.tickets.side-conversations.index');
            Route::post('/tickets/{ticket}/side-conversations', [SideConversationController::class, 'store'])->name('escalated.admin.tickets.side-conversations.store');
            Route::post('/tickets/{ticket}/side-conversations/{sideConversation}/reply', [SideConversationController::class, 'reply'])->name('escalated.admin.tickets.side-conversations.reply');
            Route::post('/tickets/{ticket}/side-conversations/{sideConversation}/close', [SideConversationController::class, 'close'])->name('escalated.admin.tickets.side-conversations.close');
        });

        Route::get('/settings', [SettingsController::class, 'index'])->name('escalated.admin.settings');
        Route::post('/settings', [SettingsController::class, 'update'])->name('escalated.admin.settings.update');

        Route::resource('departments', DepartmentController::class)
            ->names('escalated.admin.departments')
            ->except(['show']);

        Route::resource('sla-policies', SlaPolicyController::class)
            ->names('escalated.admin.sla-policies')
            ->except(['show']);

        Route::resource('escalation-rules', EscalationRuleController::class)
            ->names('escalated.admin.escalation-rules')
            ->except(['show']);

        Route::get('/tags', [TagController::class, 'index'])->name('escalated.admin.tags.index');
        Route::post('/tags', [TagController::class, 'store'])->name('escalated.admin.tags.store');
        Route::put('/tags/{tag}', [TagController::class, 'update'])->name('escalated.admin.tags.update');
        Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('escalated.admin.tags.destroy');

        Route::get('/canned-responses', [CannedResponseController::class, 'index'])->name('escalated.admin.canned-responses.index');
        Route::post('/canned-responses', [CannedResponseController::class, 'store'])->name('escalated.admin.canned-responses.store');
        Route::put('/canned-responses/{cannedResponse}', [CannedResponseController::class, 'update'])->name('escalated.admin.canned-responses.update');
        Route::delete('/canned-responses/{cannedResponse}', [CannedResponseController::class, 'destroy'])->name('escalated.admin.canned-responses.destroy');

        Route::get('/macros', [MacroController::class, 'index'])->name('escalated.admin.macros.index');
        Route::post('/macros', [MacroController::class, 'store'])->name('escalated.admin.macros.store');
        Route::put('/macros/{macro}', [MacroController::class, 'update'])->name('escalated.admin.macros.update');
        Route::delete('/macros/{macro}', [MacroController::class, 'destroy'])->name('escalated.admin.macros.destroy');

        // Custom Fields
        Route::resource('custom-fields', CustomFieldController::class)
            ->names('escalated.admin.custom-fields')
            ->except(['show']);
        Route::post('/custom-fields/reorder', [CustomFieldController::class, 'reorder'])
            ->name('escalated.admin.custom-fields.reorder');

        // Statuses
        Route::resource('statuses', StatusController::class)
            ->names('escalated.admin.statuses')
            ->except(['show']);

        // Business Hours
        Route::resource('business-hours', BusinessHoursController::class)
            ->names('escalated.admin.business-hours')
            ->except(['show']);

        // Roles: only while roles & permissions is switched on (404 otherwise).
        Route::resource('roles', RoleController::class)
            ->names('escalated.admin.roles')
            ->except(['show'])
            ->middleware(EnsureFeatureEnabled::class.':roles_permissions');

        // Users (host User model: list + grant/revoke admin/agent)
        Route::get('/users', [UserController::class, 'index'])->name('escalated.admin.users.index');
        Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])->name('escalated.admin.users.role');
        Route::put('/users/{user}/roles', [UserController::class, 'updateRoles'])
            ->middleware(EnsureFeatureEnabled::class.':roles_permissions')
            ->name('escalated.admin.users.roles');

        // Audit Log
        Route::get('/audit-log', [AuditLogController::class, 'index'])
            ->name('escalated.admin.audit-log');

        // Skills
        Route::resource('skills', SkillController::class)
            ->names('escalated.admin.skills')
            ->except(['show']);

        // Agent Capacity
        Route::get('/capacity', [CapacityController::class, 'index'])->name('escalated.admin.capacity.index');
        Route::put('/capacity/{capacity}', [CapacityController::class, 'update'])->name('escalated.admin.capacity.update');

        // Automations
        Route::resource('automations', AutomationController::class)
            ->names('escalated.admin.automations')
            ->except(['show']);

        // Webhooks
        Route::resource('webhooks', WebhookController::class)
            ->names('escalated.admin.webhooks')
            ->except(['show']);
        Route::get('/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries'])
            ->name('escalated.admin.webhooks.deliveries');
        Route::post('/webhooks/deliveries/{delivery}/retry', [WebhookController::class, 'retry'])
            ->name('escalated.admin.webhooks.retry');

        // Knowledge Base
        Route::resource('kb-articles', ArticleController::class)
            ->names('escalated.admin.kb-articles')
            ->except(['show']);
        Route::resource('kb-categories', ArticleCategoryController::class)
            ->names('escalated.admin.kb-categories')
            ->except(['show', 'create', 'edit']);

        // Reports sub-pages
        Route::get('/reports/dashboard', [ReportController::class, 'dashboard'])->name('escalated.admin.reports.dashboard');
        Route::get('/reports/agents', [ReportController::class, 'agents'])->name('escalated.admin.reports.agents');
        Route::get('/reports/sla', [ReportController::class, 'sla'])->name('escalated.admin.reports.sla');
        Route::get('/reports/csat', [ReportController::class, 'csat'])->name('escalated.admin.reports.csat');

        // Advanced reporting endpoints
        Route::get('/reports/sla-trends', [ReportController::class, 'slaTrends'])->name('escalated.admin.reports.sla-trends');
        Route::get('/reports/frt', [ReportController::class, 'firstResponseTime'])->name('escalated.admin.reports.frt');
        Route::get('/reports/resolution', [ReportController::class, 'resolutionTime'])->name('escalated.admin.reports.resolution');
        // The names the shared frontend links to. frt/resolution above stay for existing links.
        Route::get('/reports/response-times', [ReportController::class, 'firstResponseTime'])->name('escalated.admin.reports.response-times');
        Route::get('/reports/resolution-times', [ReportController::class, 'resolutionTime'])->name('escalated.admin.reports.resolution-times');
        Route::get('/reports/agent-ranking', [ReportController::class, 'agentRanking'])->name('escalated.admin.reports.agent-ranking');
        Route::get('/reports/agent/{id}/detail', [ReportController::class, 'agentDetail'])->name('escalated.admin.reports.agent-detail');
        Route::get('/reports/cohorts', [ReportController::class, 'cohortAnalysis'])->name('escalated.admin.reports.cohorts');
        Route::get('/reports/comparison', [ReportController::class, 'periodComparison'])->name('escalated.admin.reports.comparison');
        Route::get('/reports/export/{type}', [ReportController::class, 'export'])->name('escalated.admin.reports.export');

        // CSAT Settings
        Route::get('/settings/csat', [CsatSettingsController::class, 'index'])->name('escalated.admin.settings.csat');
        Route::post('/settings/csat', [CsatSettingsController::class, 'update'])->name('escalated.admin.settings.csat.update');

        // MCP server (connect an AI assistant), docs/mcp.md
        Route::get('/settings/mcp', [McpSettingsController::class, 'index'])->name('escalated.admin.settings.mcp');
        Route::post('/settings/mcp', [McpSettingsController::class, 'update'])->name('escalated.admin.settings.mcp.update');

        // Public Ticket (guest policy) settings
        Route::get('/settings/public-tickets', [PublicTicketsSettingsController::class, 'index'])
            ->name('escalated.admin.settings.public-tickets');
        Route::put('/settings/public-tickets', [PublicTicketsSettingsController::class, 'update'])
            ->name('escalated.admin.settings.public-tickets.update');

        // SSO Settings
        Route::middleware(EnsureFeatureEnabled::class.':sso')->group(function () {
            Route::get('/settings/sso', [SsoSettingsController::class, 'index'])->name('escalated.admin.settings.sso');
            Route::post('/settings/sso', [SsoSettingsController::class, 'update'])->name('escalated.admin.settings.sso.update');
        });

        // Database connection. Read-only when escalated.connection pins it in
        // config; see DatabaseConnectionController for why the choice is stored
        // in a file rather than in the database it selects.
        Route::get('/settings/database', [DatabaseConnectionController::class, 'index'])->name('escalated.admin.settings.database');
        Route::post('/settings/database/test', [DatabaseConnectionController::class, 'test'])->name('escalated.admin.settings.database.test');
        Route::post('/settings/database', [DatabaseConnectionController::class, 'update'])->name('escalated.admin.settings.database.update');

        // Data Retention
        Route::get('/settings/data-retention', [DataRetentionController::class, 'index'])->name('escalated.admin.settings.data-retention');
        Route::post('/settings/data-retention', [DataRetentionController::class, 'update'])->name('escalated.admin.settings.data-retention.update');

        // AI assist (docs/ai-assist.md). The page stays reachable while the
        // feature is off, so an admin can set it up and turn it on.
        Route::get('/settings/ai', [AiAssistSettingsController::class, 'index'])->name('escalated.admin.settings.ai');
        Route::post('/settings/ai', [AiAssistSettingsController::class, 'update'])->name('escalated.admin.settings.ai.update');
        Route::get('/settings/ai/usage', [AiAssistSettingsController::class, 'usage'])->name('escalated.admin.settings.ai.usage');
        Route::post('/settings/ai/test', [AiAssistSettingsController::class, 'test'])->name('escalated.admin.settings.ai.test');
        Route::post('/settings/ai/models', [AiAssistSettingsController::class, 'models'])->name('escalated.admin.settings.ai.models');
        Route::post('/settings/ai/connections', [AiAssistSettingsController::class, 'storeConnection'])->name('escalated.admin.settings.ai.connections.store');
        Route::put('/settings/ai/connections/{connection}', [AiAssistSettingsController::class, 'updateConnection'])->whereNumber('connection')->name('escalated.admin.settings.ai.connections.update');
        Route::delete('/settings/ai/connections/{connection}', [AiAssistSettingsController::class, 'destroyConnection'])->whereNumber('connection')->name('escalated.admin.settings.ai.connections.destroy');

        // Email Channel Settings
        Route::get('/settings/email', [EmailSettingsController::class, 'index'])->name('escalated.admin.settings.email');
        Route::post('/settings/email', [EmailSettingsController::class, 'update'])->name('escalated.admin.settings.email.update');

        // Custom Objects
        Route::resource('custom-objects', CustomObjectController::class)
            ->names('escalated.admin.custom-objects')
            ->except(['show']);
        Route::get('/custom-objects/{customObject}/records', [CustomObjectController::class, 'records'])->name('escalated.admin.custom-objects.records');
        Route::post('/custom-objects/{customObject}/records', [CustomObjectController::class, 'storeRecord'])->name('escalated.admin.custom-objects.records.store');
        Route::put('/custom-objects/{customObject}/records/{record}', [CustomObjectController::class, 'updateRecord'])->name('escalated.admin.custom-objects.records.update');
        Route::delete('/custom-objects/{customObject}/records/{record}', [CustomObjectController::class, 'destroyRecord'])->name('escalated.admin.custom-objects.records.destroy');

        // Saved Views
        Route::get('/saved-views', [SavedViewController::class, 'index'])->name('escalated.admin.saved-views.index');
        Route::post('/saved-views', [SavedViewController::class, 'store'])->name('escalated.admin.saved-views.store');
        Route::put('/saved-views/{savedView}', [SavedViewController::class, 'update'])->name('escalated.admin.saved-views.update');
        Route::delete('/saved-views/{savedView}', [SavedViewController::class, 'destroy'])->name('escalated.admin.saved-views.destroy');
        Route::post('/saved-views/reorder', [SavedViewController::class, 'reorder'])->name('escalated.admin.saved-views.reorder');

        // Live Chat
        Route::post('/chat/status', [ChatController::class, 'updateStatus'])->name('escalated.admin.chat.status');
        Route::get('/chat/active', [ChatController::class, 'index'])->name('escalated.admin.chat.active');
        Route::get('/chat/queue', [ChatController::class, 'queue'])->name('escalated.admin.chat.queue');
        Route::post('/chat/{session}/accept', [ChatController::class, 'accept'])->name('escalated.admin.chat.accept');
        Route::post('/chat/{session}/end', [ChatController::class, 'end'])->name('escalated.admin.chat.end');
        Route::post('/chat/{session}/transfer', [ChatController::class, 'transfer'])->name('escalated.admin.chat.transfer');
        Route::post('/chat/{session}/message', [ChatController::class, 'message'])->name('escalated.admin.chat.message');
        Route::post('/chat/{session}/typing', [ChatController::class, 'typing'])->name('escalated.admin.chat.typing');

        // Chat Routing Rules
        Route::get('/chat/routing-rules', [ChatRoutingRuleController::class, 'index'])->name('escalated.admin.chat.routing-rules.index');
        Route::post('/chat/routing-rules', [ChatRoutingRuleController::class, 'store'])->name('escalated.admin.chat.routing-rules.store');
        Route::put('/chat/routing-rules/{routingRule}', [ChatRoutingRuleController::class, 'update'])->name('escalated.admin.chat.routing-rules.update');
        Route::delete('/chat/routing-rules/{routingRule}', [ChatRoutingRuleController::class, 'destroy'])->name('escalated.admin.chat.routing-rules.destroy');

        // Chat Settings
        Route::get('/chat/settings', [ChatSettingsController::class, 'index'])->name('escalated.admin.chat.settings');
        Route::post('/chat/settings', [ChatSettingsController::class, 'update'])->name('escalated.admin.chat.settings.update');

        // Workflows
        Route::get('/workflows', [WorkflowController::class, 'index'])->name('escalated.admin.workflows.index');
        Route::get('/workflows/create', [WorkflowController::class, 'create'])->name('escalated.admin.workflows.create');
        // Registered before /workflows/{workflow}, which would otherwise read "logs" as a workflow id.
        Route::get('/workflows/logs', [WorkflowController::class, 'logs'])->name('escalated.admin.workflows.logs');
        Route::post('/workflows', [WorkflowController::class, 'store'])->name('escalated.admin.workflows.store');
        Route::get('/workflows/{workflow}', [WorkflowController::class, 'edit'])->name('escalated.admin.workflows.edit');
        Route::put('/workflows/{workflow}', [WorkflowController::class, 'update'])->name('escalated.admin.workflows.update');
        Route::delete('/workflows/{workflow}', [WorkflowController::class, 'destroy'])->name('escalated.admin.workflows.destroy');
        Route::post('/workflows/{workflow}/toggle', [WorkflowController::class, 'toggle'])->name('escalated.admin.workflows.toggle');
        Route::post('/workflows/reorder', [WorkflowController::class, 'reorder'])->name('escalated.admin.workflows.reorder');
        Route::get('/workflows/{workflow}/logs', [WorkflowController::class, 'workflowLogs'])->name('escalated.admin.workflows.workflow-logs');
        Route::post('/workflows/{workflow}/test', [WorkflowController::class, 'test'])->name('escalated.admin.workflows.test');

        // Import (admin-only — inherits EnsureIsAdmin middleware from parent group)
        Route::prefix('import')->name('escalated.admin.import.')->group(function () {
            Route::get('/', [ImportController::class, 'index'])->name('index');
            Route::get('/{platform}/connect', [ImportController::class, 'connect'])->name('connect');
            Route::post('/{platform}/test-connection', [ImportController::class, 'testConnection'])->name('test-connection');
            Route::get('/{platform}/mapping', [ImportController::class, 'mapping'])->name('mapping');
            Route::post('/{platform}/review', [ImportController::class, 'review'])->name('review');
            Route::post('/{platform}/start', [ImportController::class, 'start'])->name('start');
            Route::get('/progress/{jobId}', [ImportController::class, 'progress'])->name('progress');
            Route::get('/status/{jobId}', [ImportController::class, 'status'])->name('status');
            Route::post('/pause/{jobId}', [ImportController::class, 'pause'])->name('pause');
            Route::post('/resume/{jobId}', [ImportController::class, 'resume'])->name('resume');
            Route::post('/cancel/{jobId}', [ImportController::class, 'cancel'])->name('cancel');
        });
    });

// Two-factor authentication (ADR 2026-10-29-configurable-access-features).
// 404 while escalated.access.two_factor is off.
//
// Enrolment is about the signed-in user's own account, so every staff user
// reaches it, not only admins. It keeps its /admin/settings URL and names.
Route::middleware(array_merge(config('escalated.routes.admin_middleware', ['web', 'auth']), [
    EnsureFeatureEnabled::class.':two_factor', EnsureIsStaff::class, RequireTwoFactor::class,
]))
    ->prefix(config('escalated.routes.prefix', 'support').'/admin')
    ->group(function () {
        Route::get('/settings/two-factor', [TwoFactorController::class, 'index'])->name('escalated.admin.two-factor.index');
        Route::post('/settings/two-factor/setup', [TwoFactorController::class, 'setup'])->name('escalated.admin.two-factor.setup');
        Route::post('/settings/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('escalated.admin.two-factor.confirm');
        Route::post('/settings/two-factor/disable', [TwoFactorController::class, 'disable'])
            ->middleware('throttle:escalated-two-factor')
            ->name('escalated.admin.two-factor.disable');
    });

// The challenge after the host's password login.
Route::middleware(array_merge(config('escalated.routes.admin_middleware', ['web', 'auth']), [
    EnsureFeatureEnabled::class.':two_factor',
]))
    ->prefix(config('escalated.routes.prefix', 'support'))
    ->group(function () {
        Route::get('/two-factor/challenge', [TwoFactorChallengeController::class, 'show'])->name('escalated.two-factor.challenge');
        Route::post('/two-factor/challenge', [TwoFactorChallengeController::class, 'verify'])
            ->middleware('throttle:escalated-two-factor')
            ->name('escalated.two-factor.verify');
    });

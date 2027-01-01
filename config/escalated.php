<?php

return [

    // Agent access: 'all' preserves existing behavior; 'department' limits
    // tickets to department_agent membership. Admins retain tenant-wide access.
    'visibility' => env('ESCALATED_VISIBILITY', 'all'),

    'accounts' => [
        'enabled' => env('ESCALATED_ACCOUNTS_ENABLED', false),
        // Implements Contracts\TicketAccountResolver, or bind that interface.
        'resolver' => null,
        // Independent of department visibility; both restrictions intersect.
        'scope_agents' => env('ESCALATED_ACCOUNT_VISIBILITY', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hosting Mode
    |--------------------------------------------------------------------------
    |
    | Determines how ticket data is stored and synced.
    | - "self-hosted": All data in local DB. No external calls.
    | - "synced": Local DB + events synced to cloud.escalated.dev
    | - "cloud": All CRUD proxied to cloud.escalated.dev
    |
    */
    'mode' => env('ESCALATED_MODE', 'self-hosted'),

    // Enable only after assigning legacy data with escalated:tenant-backfill.
    // The host resolver implements Contracts\TenantResolver; never use a posted
    // tenant_id as proof of membership. Missing context denies access.
    'tenancy' => [
        'enabled' => env('ESCALATED_TENANCY_ENABLED', false),
        'resolver' => null,
        // A Contracts\TenantCatalog implementation used for per-account cron work.
        'catalog' => null,
        // Fully qualified host middleware classes that select the current
        // account/domain. They run after session/auth and before tenant resolution.
        'middleware' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | `user_display_column` is the column Escalated reads + searches to
    | show the requester's human-readable name. Defaults to `name`.
    |
    | If your `users` table uses split columns (e.g. `first_name` /
    | `last_name`) or any other schema without a single `name` column,
    | point this at whichever column holds the display text (e.g.
    | `'first_name'`). If the configured column doesn't exist on the
    | table at all, Escalated silently falls back to searching the
    | `email` column — so no code changes are required for hosts with
    | non-standard user schemas.
    |
    */
    'user_model' => env('ESCALATED_USER_MODEL', 'App\\Models\\User'),
    'user_display_column' => env('ESCALATED_USER_DISPLAY_COLUMN', 'name'),

    // The fields of a user (requester, author, assignee, ...) that Escalated's
    // pages send to the browser, besides the key and the display column. Add
    // the ones your own versions of the pages read. These are all the ones the
    // standard pages read; a requester's organization goes out by name, as
    // the ticket's `organization`.
    'page_user_fields' => ['name', 'email', 'avatar', 'is_online'],

    /*
    |--------------------------------------------------------------------------
    | User Key Type
    |--------------------------------------------------------------------------
    |
    | Column type for the user-referencing foreign keys Escalated creates
    | (ticket_followers.user_id, agent_profiles.user_id, tickets.assigned_to,
    | etc.). Defaults to 'auto', which reflects your user model's key type so
    | UUID/ULID/string-keyed user tables migrate cleanly with no edits. Set
    | explicitly to 'bigint', 'uuid', 'ulid', or 'string' to override.
    |
    | Note: this affects columns at migration time. Apps that already migrated
    | (e.g. as 'bigint') keep their existing columns; switching key types after
    | install requires a manual migration.
    |
    */
    'user_key_type' => env('ESCALATED_USER_KEY_TYPE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | App Name
    |--------------------------------------------------------------------------
    |
    | The brand name newsletters are sent under. `null` uses `app.name`.
    |
    */
    'app_name' => env('ESCALATED_APP_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Hosted / Cloud Configuration
    |--------------------------------------------------------------------------
    */
    'hosted' => [
        'api_url' => env('ESCALATED_API_URL', 'https://cloud.escalated.dev/api/v1'),
        'api_key' => env('ESCALATED_API_KEY'),

        // Queue name for Synced-mode event delivery (SyncEventToCloud).
        // null uses the default queue of the default connection.
        'queue' => env('ESCALATED_SYNC_QUEUE'),

        // Webhook signing secret minted on the cloud for this connected
        // site. Required for the cloud -> site receiver at
        // POST /escalated/cloud/webhook; the route answers 503 without it.
        'signing_secret' => env('ESCALATED_CLOUD_SIGNING_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    */
    'routes' => [
        'enabled' => true,
        'prefix' => 'support',
        'middleware' => ['web', 'auth'],
        'admin_middleware' => ['web', 'auth'],

        // Extra middleware for the customer portal and customer knowledge
        // base, added after `middleware`. Both accept any signed-in user by
        // default. For a staff-only install set e.g. ['can:escalated-agent'],
        // and turn off guest.routes_enabled and widget.enabled.
        'customer_middleware' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | UI Layer
    |--------------------------------------------------------------------------
    |
    | Controls whether the built-in Inertia UI is enabled. When disabled,
    | only core functionality is available: API routes, commands, events,
    | migrations, and the plugin runtime. This lets teams use a custom
    | frontend (Blade, Livewire, etc.) while keeping the ticketing backend.
    |
    */
    'ui' => [
        'enabled' => env('ESCALATED_UI_ENABLED', true),

        /*
        |----------------------------------------------------------------------
        | Embed the admin in your own admin panel (optional)
        |----------------------------------------------------------------------
        |
        | Off by default: the standalone admin at /{prefix}/admin is used and
        | nothing below has any effect. Turned on, Escalated's admin routes
        | move under `prefix` and `middleware`, pages carry an embed flag and
        | the admin menu is shared as `escalated.navigation` for your own
        | sidebar. Same as calling Escalated::embedAdmin() in a service
        | provider's register(). See docs/embedding-admin.md.
        |
        | - mode: 'layout' (your Vue layout or your root view wraps the pages)
        |   or 'iframe' (framed by an allow-listed origin).
        | - middleware: null keeps routes.admin_middleware (['web', 'auth']).
        | - replace_admin_gate: true removes Escalated's admin gate from these
        |   routes so your middleware alone decides. Only set it if your
        |   middleware restricts the routes to admins.
        | - layout: name of the host layout the frontend's `layouts` option
        |   should use for embedded pages.
        | - root_view: Inertia root view (Blade) for embedded pages.
        | - frame_ancestors: iframe mode only; exact origins allowed to frame
        |   the admin (comma-separated in the env var). No wildcards.
        |
        */
        'embed' => [
            'enabled' => env('ESCALATED_EMBED', false),
            'mode' => env('ESCALATED_EMBED_MODE', 'layout'),
            'prefix' => env('ESCALATED_EMBED_PREFIX', 'admin/support'),
            'middleware' => null,
            'replace_admin_gate' => false,
            'layout' => null,
            'root_view' => null,
            'frame_ancestors' => array_values(array_filter(array_map('trim', explode(',', (string) env('ESCALATED_EMBED_FRAME_ANCESTORS', ''))))),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Table Prefix
    |--------------------------------------------------------------------------
    */
    'table_prefix' => env('ESCALATED_TABLE_PREFIX', 'escalated_'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection
    |--------------------------------------------------------------------------
    |
    | The connection Escalated's own tables live on, named as in your
    | `config/database.php`. `null` means "whatever the application's default
    | connection is", which is the historical behaviour and what almost every
    | host wants.
    |
    | Set it when the support tables belong somewhere other than your primary
    | database: a schema shared with a legacy system, a separate reporting or
    | archive store, or simply a host that would rather keep ticketing data out
    | of the application database entirely.
    |
    | This governs Escalated's models, migrations, query-builder reads and
    | transactions. It deliberately does NOT move your users table: the host
    | owns that, and Escalated follows your user model to wherever it already
    | lives. Escalated stores host user ids as plain unconstrained columns, so
    | the two can sit on different connections — or different servers — without
    | a foreign key that could not span them.
    |
    | Changing this after install does not move existing data. Migrate the
    | tables yourself, or run the package migrations against the new connection
    | and copy the rows across.
    |
    */
    'connection' => env('ESCALATED_DB_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Tickets
    |--------------------------------------------------------------------------
    */
    'tickets' => [
        'allow_customer_close' => true,
        'auto_close_resolved_after_days' => 7,
        'max_attachments_per_reply' => 5,
        'max_attachment_size_kb' => 10240,

        // Require every new ticket to have a department. A ticket created
        // without one gets default_department_id; with no (existing) default,
        // creation fails with a department_id validation error. Imports are
        // exempt. See docs/ticket-access-and-routing.md.
        'require_department' => env('ESCALATED_REQUIRE_DEPARTMENT', false),
        'default_department_id' => env('ESCALATED_DEFAULT_DEPARTMENT_ID'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent Inbox
    |--------------------------------------------------------------------------
    |
    | The agent panel's rail counts, views and stat strip (`inbox` prop) are
    | count queries per agent and queue. They are cached per agent for this
    | many seconds; 0 recomputes them on every request.
    |
    */
    'agent_inbox' => [
        'cache_seconds' => (int) env('ESCALATED_AGENT_INBOX_CACHE_SECONDS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer Online Status
    |--------------------------------------------------------------------------
    |
    | Agent pages show a customer as online when the customer portal or the
    | widget saw them within this many seconds. Last-seen is written at most
    | once per customer every 30 seconds.
    |
    */
    'presence' => [
        'online_window_seconds' => (int) env('ESCALATED_PRESENCE_ONLINE_WINDOW', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ticket Actions
    |--------------------------------------------------------------------------
    |
    | Register host-application actions that should appear as buttons on the
    | agent ticket screen. When clicked, Escalated dispatches the
    | TicketCustomActionTriggered event so the host app can handle the work in
    | a normal Laravel listener.
    |
    | Each action may be a class implementing TicketAction or an array with:
    | key, label, variant, confirmation, visible, enabled, and metadata.
    |
    */
    'ticket_actions' => [
        'actions' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Priorities
    |--------------------------------------------------------------------------
    */
    'priorities' => ['low', 'medium', 'high', 'urgent', 'critical'],
    'default_priority' => 'medium',

    /*
    |--------------------------------------------------------------------------
    | Statuses & Transitions
    |--------------------------------------------------------------------------
    */
    'statuses' => [
        'open', 'in_progress', 'waiting_on_customer', 'waiting_on_agent',
        'escalated', 'resolved', 'closed', 'reopened', 'live',
    ],

    'transitions' => [
        'open' => ['in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
        'in_progress' => ['waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
        'waiting_on_customer' => ['open', 'in_progress', 'resolved', 'closed'],
        'waiting_on_agent' => ['open', 'in_progress', 'escalated', 'resolved', 'closed'],
        'escalated' => ['in_progress', 'resolved', 'closed'],
        'resolved' => ['reopened', 'closed'],
        'closed' => ['reopened'],
        'reopened' => ['in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
        'live' => ['open', 'resolved', 'closed'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Workflow Conditions
    |--------------------------------------------------------------------------
    |
    | The fields a workflow condition may read from the ticket's requester
    | (your user model) as `requester.<field>`, and from its department as
    | `department.<field>`. Anything else reads as empty, and so does an
    | attribute in the model's $hidden even when it is listed here. Values are
    | shown to admins who test a workflow, so list only what they may see.
    |
    */
    'workflows' => [
        'condition_fields' => [
            'requester' => ['id', 'name', 'email'],
            'department' => ['id', 'name', 'slug', 'description', 'is_active'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SLA
    |--------------------------------------------------------------------------
    */
    'sla' => [
        'enabled' => true,
        'targeted' => env('ESCALATED_TARGETED_SLA', false),
        'business_hours_only' => false,
        'business_hours' => [
            'start' => '09:00',
            'end' => '17:00',
            'timezone' => 'UTC',
            'days' => [1, 2, 3, 4, 5], // Monday through Friday
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | `webhook_url` receives every ticket event. When `webhook_secret` is set,
    | each request carries an `X-Escalated-Signature` header: the hex
    | HMAC-SHA256 of the JSON body, keyed with the secret.
    |
    */
    'notifications' => [
        'channels' => ['mail', 'database'],
        'webhook_url' => env('ESCALATED_WEBHOOK_URL'),
        'webhook_secret' => env('ESCALATED_WEBHOOK_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Email (outbound + inbound)
    |--------------------------------------------------------------------------
    |
    | `domain` is the right-hand side of RFC 5322 Message-IDs and
    | signed Reply-To addresses. Defaults to the host parsed from
    | APP_URL, then falls back to "escalated.dev".
    |
    | `inbound_secret` is the HMAC key used to sign the Reply-To local
    | part (reply+{id}.{hmac8}@domain). When set, inbound replies are
    | routed to a ticket only through that signed address. When empty,
    | Reply-To is left untouched and inbound threading falls back to the
    | unsigned Message-ID / In-Reply-To headers and subject reference.
    | Either way a reply is accepted only from the ticket's requester.
    |
    */
    'email' => [
        'domain' => env('ESCALATED_EMAIL_DOMAIN'),
        'inbound_secret' => env('ESCALATED_EMAIL_INBOUND_SECRET', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Public Guest Requests
    |--------------------------------------------------------------------------
    */
    'guest' => [
        // false: no guest portal route ({prefix}/guest/...) is registered.
        // While true, the guest_tickets_enabled setting still switches the
        // routes at runtime (they answer 404 while it is off).
        'routes_enabled' => (bool) env('ESCALATED_GUEST_ROUTES', true),
    ],

    'guest_access' => [
        // Verified guest links expire after one day; accepted range is 5 minutes
        // through 7 days. Email codes always expire in 10 minutes after 5 guesses.
        'ttl_minutes' => 1440,
        // Email-code delivery budgets per hour: per mailbox and client IP, and
        // per mailbox across all clients (never lower than the per-client one).
        'challenges_per_client_per_hour' => 3,
        'challenges_per_mailbox_per_hour' => 10,
    ],

    // Per-client-IP limits on the unauthenticated guest routes (browser,
    // widget and mobile). Over the limit: 429 with Retry-After. Submissions
    // cover ticket creation, chat start and verification codes; replies
    // cover guest replies, ratings, chat messages and lookups. Counters use
    // the app's rate-limiter cache store (`cache.limiter`); multi-server
    // deployments should point it at a shared store such as Redis. The key
    // is the client IP (an IPv6 client's /64), so hosts behind a proxy MUST
    // configure trusted proxies or every guest shares one budget. Disable
    // only when the host already throttles these routes upstream.
    'guest_rate_limits' => [
        'enabled' => (bool) env('ESCALATED_GUEST_RATE_LIMITS_ENABLED', true),
        'requests_per_minute' => 60,
        'submissions_per_minute' => 5,
        'replies_per_minute' => 30,
    ],

    // Per-user limits on the signed-in customer portal: new tickets, and
    // replies. Over the limit: 429 with Retry-After.
    'customer_rate_limits' => [
        'enabled' => (bool) env('ESCALATED_CUSTOMER_RATE_LIMITS_ENABLED', true),
        'tickets_per_minute' => 10,
        'replies_per_minute' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage (Attachments)
    |--------------------------------------------------------------------------
    */
    'storage' => [
        'disk' => env('ESCALATED_ATTACHMENTS_DISK', 'local'),
        'path' => 'escalated/attachments',
        'download_ttl_minutes' => 10,
        // Optional host session guard for downloads (null uses the default guard).
        'download_guard' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Imported Attachments
    |--------------------------------------------------------------------------
    |
    | An import adapter should send each attachment's bytes as `content`;
    | the importer stores them like any upload (`storage` above). An adapter
    | may instead send a `path` to a file it already put on `disk`, but only
    | a plain relative path inside `import_path` is accepted: absolute paths,
    | `..` segments, backslashes and anything outside that directory fail.
    |
    */
    'attachments' => [
        'disk' => env('ESCALATED_IMPORT_ATTACHMENTS_DISK', 'local'),
        'import_path' => env('ESCALATED_IMPORT_ATTACHMENTS_PATH', 'escalated/imports'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    |
    | `agent_scope` is an optional callable that receives a user query builder
    | and returns it narrowed to agents. The agent pickers use it instead of
    | checking the agent gate against the first 500 users. A closure cannot be
    | cached with `config:cache`, so set it at runtime, for example
    | `config(['escalated.authorization.agent_scope' => [AgentScope::class, 'apply']])`
    | in a service provider.
    |
    */
    'authorization' => [
        'admin_gate' => 'escalated-admin',
        'agent_gate' => 'escalated-agent',
        'agent_scope' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Access features
    |--------------------------------------------------------------------------
    |
    | Roles & permissions, two-factor authentication and single sign-on are
    | switched per installation (ADR 2026-10-29-configurable-access-features).
    | Off (the default): the feature's admin screens and routes answer 404 and
    | nothing is enforced; the host's escalated-admin / escalated-agent gates
    | decide everything, as before. On: the feature is enforced.
    |
    | These are read from configuration only. No admin setting changes them.
    |
    | roles_permissions: every admin, agent and staff API route also requires
    | its permission (src/Support/RoutePermissions.php) from the user's roles.
    | Seed the permissions and give every staff user a role first, e.g.
    | `php artisan escalated:roles:assign you@example.com admin`.
    |
    | two_factor: staff with a confirmed TOTP enrolment must pass the
    | Auth/TwoFactorChallenge page after signing in, before any admin or agent
    | route. Run the migrations first.
    |
    | sso: users sign in through the provider chosen in Admin > Settings > SSO
    | (SAML, OAuth 2 / OIDC or JWT), at {prefix}/sso/login. See `sso` below.
    |
    */
    'access' => [
        'roles_permissions' => (bool) env('ESCALATED_ROLES_PERMISSIONS', false),
        'two_factor' => (bool) env('ESCALATED_TWO_FACTOR', false),
        'sso' => (bool) env('ESCALATED_SSO', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Single sign-on
    |--------------------------------------------------------------------------
    |
    | Used while access.sso is on. The provider and its fields are chosen in
    | Admin > Settings > SSO; these are the install-level rules around it.
    |
    | sp_entity_id         SAML SP entity ID (default: the SP metadata URL).
    | allow_idp_initiated  Accept SAML responses that answer no request.
    | jwt_audience         The `aud` a JWT must carry (default: app.url).
    | jwt_require_state    Sign in with a JWT only in the browser that started
    |                      the sign-in. The IdP must return the user to
    |                      `return_to` with its `state` parameter intact.
    | clock_skew           Seconds of JWT clock skew (max 300). SAML uses
    |                      php-saml's fixed 180 seconds.
    | create_users         Create a host user for an unknown email. Off:
    |                      unknown emails are refused.
    | sync_roles           With roles & permissions on, replace the user's
    |                      roles with the role the IdP asserts (by slug).
    | guard                Auth guard to sign in on (default guard if null).
    | redirect_to          Where to land after sign-in (default: the agent
    |                      dashboard, or admin reports for admin-only users).
    |
    */
    'sso' => [
        'sp_entity_id' => env('ESCALATED_SSO_SP_ENTITY_ID'),
        'allow_idp_initiated' => (bool) env('ESCALATED_SSO_ALLOW_IDP_INITIATED', false),
        'jwt_audience' => env('ESCALATED_SSO_JWT_AUDIENCE'),
        'jwt_require_state' => (bool) env('ESCALATED_SSO_JWT_REQUIRE_STATE', false),
        'clock_skew' => (int) env('ESCALATED_SSO_CLOCK_SKEW', 120),
        'create_users' => (bool) env('ESCALATED_SSO_CREATE_USERS', false),
        'sync_roles' => (bool) env('ESCALATED_SSO_SYNC_ROLES', false),
        'guard' => env('ESCALATED_SSO_GUARD'),
        'redirect_to' => env('ESCALATED_SSO_REDIRECT_TO'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Two-factor authentication
    |--------------------------------------------------------------------------
    |
    | Used while access.two_factor is on. `required` sends every staff user
    | without an enrolment to set one up; admins can also switch it at runtime
    | with the `two_factor_required` setting, which wins once saved. `issuer`
    | is the name authenticator apps show (default: app.name).
    |
    */
    'two_factor' => [
        'required' => (bool) env('ESCALATED_TWO_FACTOR_REQUIRED', false),
        'issuer' => env('ESCALATED_TWO_FACTOR_ISSUER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduling
    |--------------------------------------------------------------------------
    |
    | These commands must run on a schedule or SLA checks, escalation rules,
    | automations and snooze wake-ups never happen. With auto_register on,
    | the package adds them to the Laravel scheduler, so only `schedule:run`
    | needs a cron entry. `escalated:install` turns it on for new installs.
    | Admin > Settings and Reports warn when escalated:check-sla has not run
    | for 15 minutes.
    |
    |   escalated:check-sla, process-delayed-actions,
    |   wake-snoozed-tickets                          every minute
    |   escalated:evaluate-escalations, run-automations  every five minutes
    |   escalated:close-resolved                      daily
    |   escalated:purge-activities                    weekly
    |
    | Commands for optional features are added only while the feature is on:
    | close-idle-chats and cleanup-abandoned-chats (chat.enabled),
    | newsletters:dispatch (enable_newsletters), and poll-imap (inbound email
    | on the imap adapter).
    |
    */
    'scheduling' => [
        'auto_register' => (bool) env('ESCALATED_SCHEDULE_AUTO_REGISTER', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Activity Log
    |--------------------------------------------------------------------------
    */
    'activity_log' => [
        'retention_days' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugins
    |--------------------------------------------------------------------------
    |
    | Configure the WordPress-style plugin/extension system. Plugins allow
    | third-party developers to extend Escalated with custom functionality.
    |
    */
    'plugins' => [
        'enabled' => env('ESCALATED_PLUGINS_ENABLED', true),
        'path' => app_path('Plugins/Escalated'),

        // SDK plugins run in a Node.js subprocess. Nothing is spawned while
        // the runtime_command script is missing (npm install
        // @escalated-dev/plugin-runtime), so this is safe to leave on.
        'sdk_enabled' => env('ESCALATED_PLUGINS_SDK_ENABLED', true),
        'runtime_command' => env('ESCALATED_PLUGINS_RUNTIME_COMMAND', 'node node_modules/@escalated-dev/plugin-runtime/build/bin/escalated-plugins.js'),
        // Working directory for the subprocess. `null` uses base_path().
        'runtime_cwd' => env('ESCALATED_PLUGINS_RUNTIME_CWD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugin Marketplace
    |--------------------------------------------------------------------------
    |
    | `url` overrides the marketplace API base. `null` uses each command's
    | default: `escalated:plugin` calls marketplace.escalated.dev, and
    | `escalated:plugin:install` calls `hosted.api_url`.
    |
    | `public_key_path` is the key `escalated:plugin:install` verifies artifact
    | signatures with. When it is set, an artifact without a valid signature is
    | refused, and so are uploads in the admin panel and `escalated:plugin
    | install`, which carry no signature. Without one, verification is
    | skipped with a warning.
    |
    | `version` is sent as the `X-Escalated-Version` header. `null` sends the
    | built-in default.
    |
    */
    'marketplace' => [
        'url' => env('ESCALATED_MARKETPLACE_URL'),
        'public_key_path' => env('ESCALATED_MARKETPLACE_PUBLIC_KEY_PATH'),
    ],

    'version' => env('ESCALATED_VERSION'),

    /*
    |--------------------------------------------------------------------------
    | Inbound Email
    |--------------------------------------------------------------------------
    |
    | Configure inbound email processing to create and reply to tickets via
    | email. Supports Mailgun, Postmark, SES webhooks, and IMAP polling.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | REST API
    |--------------------------------------------------------------------------
    |
    | Enable the REST API for external integrations (desktop app, mobile, etc.).
    | Tokens are managed via the admin panel.
    |
    */
    'api' => [
        'max_metadata_bytes' => 16384,
        'enabled' => env('ESCALATED_API_ENABLED', false),
        'rate_limit' => env('ESCALATED_API_RATE_LIMIT', 60),
        // Lifetime of tokens issued by the mobile login, register and refresh
        // endpoints (null = no expiry). A refreshed token never expires later
        // than the token it replaces.
        'token_expiry_days' => null,
        // Lifetime of tokens issued to the browser extension by
        // POST {prefix}/auth/exchange (null = no expiry).
        'extension_token_expiry_days' => null,
        // Extra redirect_uri patterns the browser extension connect page
        // accepts besides https://<32 letters a-p>.chromiumapp.org/, as PCRE
        // strings with delimiters, e.g. '#\Ahttps://(?<id>[a-z0-9]{32})\.example\.org/\z#'.
        // The whole match must equal the whole redirect_uri, so ^ and $ alone
        // are not relied on. A named group `id` gives the extension ID;
        // otherwise it is the first label of the host. See
        // docs/browser-extension.md.
        'extension_redirect_patterns' => [],
        'prefix' => 'support/api/v1',
        'mobile_prefix' => 'support/api/v1/mobile',
    ],

    // The customer mobile API under api.mobile_prefix (register, login,
    // customer tickets, knowledge base, guest tickets). Loaded only while
    // api.enabled is also on. Its routes do not use routes.customer_middleware,
    // so a staff-only install turns it off.
    'mobile_api' => [
        'enabled' => (bool) env('ESCALATED_MOBILE_API', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server (connect an AI assistant)
    |--------------------------------------------------------------------------
    |
    | A remote MCP endpoint at {api.prefix}/mcp so an agent's own AI assistant
    | (Claude Code, Claude Desktop, Cursor, VS Code, ...) can read and work
    | tickets as that agent, with a staff API token the agent creates on the
    | "Connect an AI assistant" page. It does not need api.enabled.
    |
    | These are fallbacks: an admin's choice on Admin > Settings > MCP (the
    | mcp_enabled, mcp_allow_customer_replies and mcp_allow_ticket_updates
    | settings) wins once saved. While it is off the endpoint and the agent
    | page answer 404. See docs/mcp.md.
    |
    | `allowed_origins` lists extra browser origins (scheme://host[:port])
    | allowed to call the endpoint. Requests without an Origin header (every
    | desktop and command-line client) and from this app's own origin are
    | always allowed.
    |
    */
    'mcp' => [
        'enabled' => (bool) env('ESCALATED_MCP_ENABLED', false),
        'allow_customer_replies' => (bool) env('ESCALATED_MCP_ALLOW_CUSTOMER_REPLIES', false),
        'allow_ticket_updates' => (bool) env('ESCALATED_MCP_ALLOW_TICKET_UPDATES', true),
        'allowed_origins' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Broadcasting / Real-time
    |--------------------------------------------------------------------------
    |
    | Broadcast ticket, chat and agent-notification events over WebSockets,
    | and register the channel authorisation for them. Off (the default),
    | nothing is broadcast. Needs a broadcasting driver (Reverb, Pusher,
    | Ably, Soketi, ...) in the host app, and Laravel Echo in the browser,
    | on window.Echo or passed to EscalatedPlugin as `echo`.
    |
    | Live chat needs this on: without it agents only see new chats,
    | messages and typing after reloading. The agent ticket list reloads
    | itself every 30 seconds without Echo (frontend 0.12.12+); the widget
    | polls for chat messages either way. See
    | docs/agent-panel.md#real-time-updates.
    |
    */
    'broadcasting' => [
        'enabled' => env('ESCALATED_BROADCASTING_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live Chat
    |--------------------------------------------------------------------------
    |
    | Configure the live chat / widget chat feature. Chat sessions are
    | tickets with status "live" and channel "chat" that stream messages
    | in real-time via WebSocket.
    |
    */
    'chat' => [
        'enabled' => env('ESCALATED_CHAT_ENABLED', false),
        'sound_enabled' => true,
        'auto_close_idle_minutes' => 30,
        'abandoned_timeout_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Embedding the Widget on Other Sites
    |--------------------------------------------------------------------------
    |
    | The support widget, ticket form and live chat can be embedded on a
    | site other than the one Escalated runs on. List each embedding site's
    | origin (scheme://host[:port], no path). A leading "*." matches any
    | subdomain, e.g. "https://*.example.com"; a bare "*" is not accepted.
    | Admins can add more origins in Admin > Settings > Support Widget.
    |
    | Requests from a listed origin get CORS headers and skip the CSRF
    | check. They always run as a guest: the visitor's Escalated session,
    | if any, is ignored. Requests from any other origin are handled
    | exactly as before. Empty (the default) keeps the widget same-origin.
    |
    */
    'widget' => [
        // false: no widget route ({prefix}/widget/...) is registered. While
        // true, the widget_enabled setting still switches the widget at
        // runtime.
        'enabled' => (bool) env('ESCALATED_WIDGET_ENABLED', true),
        'allowed_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ESCALATED_WIDGET_ALLOWED_ORIGINS', ''))
        ))),
        // How long browsers may cache a preflight answer, in seconds.
        'preflight_max_age' => 600,
        // Serve the standalone widget bundle at {prefix}/widget/embed.js.
        'serve_script' => true,
        // true: a visitor signed in to this app, using the widget on the same
        // origin, opens tickets and chats without an emailed code, under
        // their own account's name and email; their widget tickets and chats
        // are linked to the account. Embedding sites always need the code.
        'trust_signed_in_visitors' => (bool) env('ESCALATED_WIDGET_TRUST_SIGNED_IN', false),
    ],

    /*
    | Inbound email. `enabled` is the master switch: it registers the
    | {prefix}/inbound/{adapter} webhook routes and the IMAP poll schedule.
    | While it is on, the Admin > Settings inbound email switch, provider,
    | address and credentials override the values below at runtime. See
    | docs/inbound-email.md.
    */
    'inbound_email' => [
        'enabled' => env('ESCALATED_INBOUND_EMAIL', false),
        'adapter' => env('ESCALATED_INBOUND_ADAPTER', 'mailgun'),
        'address' => env('ESCALATED_INBOUND_ADDRESS', 'support@example.com'),

        'mailgun' => [
            'signing_key' => env('ESCALATED_MAILGUN_SIGNING_KEY'),
        ],

        'postmark' => [
            'token' => env('ESCALATED_POSTMARK_INBOUND_TOKEN'),
        ],

        'ses' => [
            'region' => env('ESCALATED_SES_REGION', 'us-east-1'),
            'topic_arn' => env('ESCALATED_SES_TOPIC_ARN'),
            // Optional: for an SES receipt rule that stores mail in S3 and
            // notifies this SNS topic (needed for mail over about 150 KB).
            // Off unless a bucket is set; only this bucket is read.
            's3_bucket' => env('ESCALATED_SES_S3_BUCKET'),
            // The bucket's region; defaults to `region` above.
            's3_region' => env('ESCALATED_SES_S3_REGION'),
            // Credentials with s3:GetObject on the bucket.
            's3_key' => env('ESCALATED_SES_S3_KEY', env('AWS_ACCESS_KEY_ID')),
            's3_secret' => env('ESCALATED_SES_S3_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            's3_session_token' => env('ESCALATED_SES_S3_SESSION_TOKEN', env('AWS_SESSION_TOKEN')),
        ],

        'imap' => [
            'host' => env('ESCALATED_IMAP_HOST'),
            'port' => env('ESCALATED_IMAP_PORT', 993),
            'encryption' => env('ESCALATED_IMAP_ENCRYPTION', 'ssl'),
            'username' => env('ESCALATED_IMAP_USERNAME'),
            'password' => env('ESCALATED_IMAP_PASSWORD'),
            'mailbox' => env('ESCALATED_IMAP_MAILBOX', 'INBOX'),
        ],

        // Agent reply by email (docs/inbound-email.md). While enabled, and
        // with escalated.email.inbound_secret set, a staff member's
        // notifications carry a Reply-To bound to them, and their reply
        // from their own mailbox posts on the ticket and is mailed to the
        // customer. Off: agent notifications keep the ticket's Reply-To.
        // Each key below can also be changed on the admin Settings page; a
        // saved setting wins over this config.
        'agent_replies' => [
            'enabled' => env('ESCALATED_AGENT_EMAIL_REPLIES', false),
            // DMARC must pass, or SPF and DKIM must both pass aligned with
            // the From domain.
            'require_authentication' => env('ESCALATED_AGENT_EMAIL_REPLIES_REQUIRE_AUTH', true),
            // Sender domains allowed to reply, e.g. ['example.com']. Empty: any.
            'allowed_domains' => [],
            // Email the staff member (at their stored address) when their
            // reply is rejected. At most three notices per person per hour.
            'notify_on_rejection' => true,
            // Postmark, Mailgun and IMAP report sender checks only through
            // an Authentication-Results header, which the sender can also
            // write. Such a header counts only when its authserv-id (the
            // name your own receiving server writes, e.g. 'mx.example.com')
            // is listed here. Empty: those replies fail sender
            // authentication (authentication_not_configured). SES verdicts
            // do not need this. Comma-separated in the env variable.
            'trusted_authserv_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('ESCALATED_AGENT_EMAIL_REPLIES_TRUSTED_AUTHSERV_IDS', ''))))),
        ],

        // What an emailed reply does to a resolved or closed ticket:
        // 'always' reopens both, 'resolved_only' reopens a resolved ticket
        // and leaves a closed one closed, 'never' leaves the status alone.
        'reopen_on_reply' => [
            'requester' => env('ESCALATED_REOPEN_ON_REQUESTER_REPLY', 'always'),
            'agent' => env('ESCALATED_REOPEN_ON_AGENT_REPLY', 'never'),
        ],

        // Cut quoted history ("On ... wrote:", Outlook's From/Sent block,
        // the "Reply above this line" marker) from a requester's emailed
        // reply before it is saved. An agent's emailed reply is always cut.
        'strip_quoted_requester_replies' => env('ESCALATED_STRIP_QUOTED_REQUESTER_REPLIES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Newsletter system
    |--------------------------------------------------------------------------
    |
    | Disabled by default. When false, no newsletter routes, controllers,
    | services, scheduler hooks, or admin UI are registered. Re-enabling
    | resumes cleanly — all data (lists, templates, deliveries) is preserved
    | when the flag is flipped off.
    |
    */
    'enable_newsletters' => env('ESCALATED_ENABLE_NEWSLETTERS', false),

    'newsletters' => [
        'default_from' => env('ESCALATED_NEWSLETTER_DEFAULT_FROM'),
        'default_reply_to' => env('ESCALATED_NEWSLETTER_DEFAULT_REPLY_TO'),
        'default_theme' => env('ESCALATED_NEWSLETTER_DEFAULT_THEME', 'default'),
        'rate_limit_per_minute' => (int) env('ESCALATED_NEWSLETTER_RATE_LIMIT', 60),
        'batch_size' => (int) env('ESCALATED_NEWSLETTER_BATCH_SIZE', 50),
        'tracking_enabled' => filter_var(env('ESCALATED_NEWSLETTER_TRACKING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'auto_pause_bounce_rate' => 0.05,
        'auto_pause_threshold' => 100,
        'claim_timeout_minutes' => 10,
        'brand_accent' => env('ESCALATED_NEWSLETTER_BRAND_ACCENT', '#2563eb'),
        'brand_logo_url' => env('ESCALATED_NEWSLETTER_BRAND_LOGO_URL'),
        'brand_physical_address' => env('ESCALATED_NEWSLETTER_BRAND_PHYSICAL_ADDRESS'),

        // The provider event webhooks refuse every request until the key for
        // that provider is set. Postmark and Mailgun use the inbound email
        // keys (ESCALATED_POSTMARK_INBOUND_TOKEN, ESCALATED_MAILGUN_SIGNING_KEY).
        // See docs/newsletters.md.
        'webhooks' => [
            // SNS topic for SES events; the inbound email topic when empty.
            'ses_topic_arn' => env('ESCALATED_NEWSLETTER_SES_TOPIC_ARN'),
            // The verification key SendGrid shows for its signed event webhook.
            'sendgrid_public_key' => env('ESCALATED_NEWSLETTER_SENDGRID_PUBLIC_KEY'),
        ],
    ],

    // Native Slack ingress supports tenant routing independently of plugins.
    // The inbound route ({prefix}/inbound/slack/{app}) is registered only
    // while enabled is true.
    'slack' => [
        'enabled' => (bool) env('ESCALATED_SLACK_ENABLED', false),
        'apps' => [],
        'plugin_app' => 'default',
        'requests_per_minute' => 600,
        'max_attempts' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Ticket subjects
    |--------------------------------------------------------------------------
    |
    | Host-app models a ticket can be *about* (a Project, Customer, asset, …),
    | distinct from the requester. Attached models should implement
    | Escalated\Laravel\Contracts\TicketSubject (or use the
    | PresentsAsTicketSubject trait) so they render in the ticket UI.
    |
    | `types` is the allowlist of morph types (class names or morph-map
    | aliases) the agent API is permitted to attach — this prevents arbitrary
    | class resolution from request input. Leave empty to disable attaching via
    | the API; programmatic $ticket->attachSubject($model) still works.
    |
    */
    'ticket_subjects' => [
        'max_per_ticket' => 100,
        // Optional callable ($actor, $subject, $ticket, $purpose): bool.
        // Tenant visibility is always enforced before this additional check.
        'authorize' => null,
        'types' => [
            // \App\Models\Project::class,
            // 'project' => \App\Models\Project::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI assist
    |--------------------------------------------------------------------------
    |
    | Suggest reply, Summarize and Rewrite on the agent ticket page, using a
    | provider connection the admin adds under Admin > Settings > AI assist
    | (bring your own key). Off by default: while `enabled` is false no AI
    | route answers (404) and nothing is sent anywhere.
    |
    | Every key below except `timeout` and `max_context_characters` is also an
    | admin setting (`ai_<key>`, e.g. `ai_enabled`). A value saved in the admin
    | wins; these are the fallbacks until one is saved. See docs/ai-assist.md.
    |
    */
    'ai' => [
        'enabled' => (bool) env('ESCALATED_AI_ENABLED', false),
        'default_connection_id' => null,
        'feature_suggest_reply' => true,
        'feature_summarize' => true,
        'feature_rewrite' => true,
        // Added to every prompt: tone, company facts, sign-off rules.
        'instructions' => '',
        'include_internal_notes' => false,
        'include_customer_email' => false,
        // Up to 3 matching published articles in the suggest-reply context.
        'knowledge_base' => true,
        'max_output_tokens' => 800,
        'temperature' => 0.3,
        // Per agent.
        'requests_per_minute' => 10,
        // Store prompt and response text in the usage log (encrypted). Off
        // keeps metadata only: who, when, which feature, tokens, duration.
        'log_content' => false,
        // Seconds to wait for the provider.
        'timeout' => (int) env('ESCALATED_AI_TIMEOUT', 60),
        // Ticket context sent to the provider; oldest messages go first.
        'max_context_characters' => 24000,
    ],

];

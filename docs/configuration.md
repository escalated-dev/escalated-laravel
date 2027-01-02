# Configuration

All configuration is in `config/escalated.php`.

For opt-in department visibility, account associations, account restrictions, and targeted SLAs, see [Ticket access and routing](ticket-access-and-routing.md). All access restrictions and targeted SLA selection are off by default.

## Hosting Mode

```php
'mode' => env('ESCALATED_MODE', 'self-hosted'),
```

Options: `self-hosted`, `synced`, `cloud`

## Routes

```php
'routes' => [
    'enabled' => true,
    'prefix' => 'support',
    'middleware' => ['web', 'auth'],
    'admin_middleware' => ['web', 'auth'],
    // Added after `middleware` on the customer portal and customer KB.
    'customer_middleware' => [],
],

'guest' => [
    'routes_enabled' => env('ESCALATED_GUEST_ROUTES', true),
],

'widget' => [
    'enabled' => env('ESCALATED_WIDGET_ENABLED', true),
    // ...
],

'slack' => [
    'enabled' => env('ESCALATED_SLACK_ENABLED', false),
    // ...
],
```

- `guest.routes_enabled`: false registers no guest portal route. While true,
  the `guest_tickets_enabled` setting still switches the portal at runtime
  (404 while off).
- `widget.enabled`: false registers no widget route (`{prefix}/widget/...`,
  including `embed.js`). While true, the `widget_enabled` setting still
  switches the widget at runtime.
- `slack.enabled`: the Slack inbound route is registered only while true.
- The cloud webhook (`/escalated/cloud/webhook`) is registered only once
  `hosted.signing_secret` is set.

### Staff-only installs

The customer portal (`{prefix}`, `{prefix}/create`, `{prefix}/{ticket}`, ...)
and customer knowledge base (`{prefix}/kb`) accept any signed-in user. Where
only staff use Escalated, a signed-in user who was never given Escalated
access could otherwise list and raise tickets. To close the portal to
everyone but staff:

```php
'routes' => [
    // ...
    'customer_middleware' => ['can:escalated-agent'],
],
```

```dotenv
ESCALATED_GUEST_ROUTES=false
ESCALATED_WIDGET_ENABLED=false
ESCALATED_MOBILE_API=false
```

A signed-in user who fails the guard gets 403 on every customer and KB route.
Any Laravel middleware works here; it runs after `routes.middleware`.

With the REST API on (`ESCALATED_API_ENABLED=true`), also turn off the customer
mobile API (`escalated.mobile_api.enabled`, `ESCALATED_MOBILE_API`, default
true). Its routes under `api.mobile_prefix` (register, login, customer
tickets, knowledge base, guest tickets) do not run `customer_middleware`;
switched off, none of them are registered. The staff REST API is unaffected.

The mobile knowledge base follows the admin settings: 404 while the knowledge
base is off, and 401 without a valid API token while it is not public. While it
is public a token is optional: a valid one identifies the reader for article
feedback, and one that is not valid is ignored.

## Mobile API accounts and limits

- `PUT {mobile_prefix}/auth/profile` needs `current_password` when `email`
  changes (422 on that field without it, 429 after 5 wrong ones in a minute).
  `email_verified_at` is cleared, and a user model implementing
  `MustVerifyEmail` is sent its verification mail. A user model on which
  `email` is not fillable refuses the change (422).
- Registration fires Laravel's `Registered` event. If a listener replaces the
  new user's password, the account is created but the answer is 422 without a
  token.
- Email addresses are unique whatever their letter case (on SQLite, for ASCII
  letters only). Mobile requests for one address wait for each other through a
  cache lock, so servers must share a cache store. Accounts created elsewhere
  (your own pages, SSO) do not take that lock.
- With `MustVerifyEmail`, mail to the help desk from an unverified account's
  address opens a guest ticket, not one of that account's. That includes
  replies to the account's existing tickets.
- Failed sign-ins are limited to 5 a minute per email and IP, and to 500 an
  hour per email. The second limit does not apply to an IP that signed in to
  the account in the last 30 days. Sign-ins in progress count until they
  succeed. Here and below, an IPv6 client counts by its /64 network, because
  devices change their address within it.
- Signed-in requests count towards `escalated.api.rate_limit` per token;
  public ones, token refreshes and refused tokens (401 or 403) count per IP.
  Over that limit, refused tokens are no longer logged. In tenant mode,
  tokens refused while the tenant is resolved count too.
- Laravel's `PasswordReset` event deletes the user's mobile tokens, and so does
  saving the configured user model with a changed `password`. That includes the
  one time Laravel replaces a hash made with older settings at web sign-in. If
  your app changes passwords without model events (a query builder update,
  `saveQuietly()`), fire `PasswordReset` or delete the tokens yourself.
  Browser extension, MCP and staff tokens are kept.

## Scheduling

```php
'scheduling' => [
    'auto_register' => env('ESCALATED_SCHEDULE_AUTO_REGISTER', false),
],
```

On: Escalated adds its recurring commands to the Laravel scheduler.
`escalated:install` turns it on for new installs. See
[Required: schedule the recurring jobs](operations.md#required-schedule-the-recurring-jobs).

## Tickets

```php
'tickets' => [
    'allow_customer_close' => true,
    'auto_close_resolved_after_days' => 7,
    'max_attachments_per_reply' => 5,
    'max_attachment_size_kb' => 10240,
],
```

## Priorities

```php
'priorities' => ['low', 'medium', 'high', 'urgent', 'critical'],
'default_priority' => 'medium',
```

## Status Transitions

Define which status transitions are allowed:

```php
'transitions' => [
    'open' => ['in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
    'in_progress' => ['open', 'waiting_on_customer', 'waiting_on_agent', 'escalated', 'resolved', 'closed'],
    'waiting_on_customer' => ['open', 'in_progress', 'resolved', 'closed'],
    'waiting_on_agent' => ['open', 'in_progress', 'resolved', 'closed'],
    'escalated' => ['in_progress', 'resolved', 'closed'],
    'resolved' => ['closed', 'reopened'],
    'closed' => ['reopened'],
    'reopened' => ['open', 'in_progress'],
],
```

## SLA

```php
'sla' => [
    'enabled' => true,
    'business_hours_only' => false,
    'business_hours' => [
        'start' => '09:00',
        'end' => '17:00',
        'timezone' => 'UTC',
        'days' => [1, 2, 3, 4, 5], // Mon-Fri
    ],
],
```

## Notifications

```php
'notifications' => [
    'channels' => ['mail', 'database'],
    'webhook_url' => env('ESCALATED_WEBHOOK_URL'),
],
```

## Storage

```php
'storage' => [
    'disk' => 'public',
    'path' => 'escalated/attachments',
],
```

## Authorization

```php
'authorization' => [
    'admin_gate' => 'escalated-admin',
    'agent_gate' => 'escalated-agent',
    'agent_scope' => null,
],
```

Staff access always comes from these gates. Where Escalated lists staff (the
skill form, @mention suggestions, the agent pickers, a plugin's `ctx.agents.all`)
it uses `agent_scope` when you set one, otherwise it checks the gates against the
first 500 users (for @mention suggestions, the first 50 that match the search).
Set `agent_scope` if you have more users than that. Without a scope, the skill
form still lists users by their `is_agent` / `is_admin` columns when the table
has them.

Tickets can be assigned only to those staff, and only if they can see the
ticket, under the visibility settings and your ticket policy's `view`. Any other
assignee is refused with a validation error on `agent_id`; automatic assignment,
rules and bulk actions skip it. Assignee and follower notifications go only to
users who are still staff when they are sent.

The panels, bulk actions, staff API and MCP server all ask the ticket policy
(`view`, `update`, `reply`, `addNote`, `assign`, `close`, `delete`), so a rule
you add with `Gate::before` or your own policy applies to each of them. A macro
is applied only if the user may take every one of its actions.

## Workflow conditions

A workflow condition can read the ticket's requester (`requester.<field>`) and
department (`department.<field>`). Only the listed fields can be read:

```php
'workflows' => [
    'condition_fields' => [
        'requester' => ['id', 'name', 'email'],
        'department' => ['id', 'name', 'slug', 'description', 'is_active'],
    ],
],
```

Add your own user columns to `requester` to use them. Any other field reads as
empty, and so does an attribute in your model's `$hidden`, listed or not. The
list covers a guest's `name` and `email` too.

### Host user schema

Escalated only assumes your users table has its key and `email`:

- `user_display_column` (default `name`) is the column shown as a user's name.
  When the table has no such column (split `first_name` / `last_name`, say),
  searches, mentions, the audit log and the skill form use `email` instead.
- The admin **Users** page switches write `is_admin` and `is_agent`. Without
  those columns the page still lists users and shows each one's access as your
  gates decide it, but the switches are read-only: change access in your app.

## Cloud/Synced Mode

```php
'hosted' => [
    'api_url' => env('ESCALATED_API_URL', 'https://cloud.escalated.dev/api/v1'),
    'api_key' => env('ESCALATED_API_KEY'),
],
```

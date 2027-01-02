# Access control: roles & permissions, two-factor, SSO

Escalated's roles & permissions, two-factor authentication and single sign-on
are **install-level switches**, off by default
([ADR 2026-10-29](https://github.com/escalated-dev/escalated-developer-context/blob/main/decisions/2026-10-29-configurable-access-features.md)).
While a switch is off its admin screens and routes answer 404 and nothing is
enforced; the host's `escalated-admin` / `escalated-agent` gates decide who may
do what, exactly as before. While it is on, the feature is enforced.

The switches are read from config only. No admin screen or stored setting
changes them.

| Feature | Config key | Env var |
|---|---|---|
| Roles & permissions | `escalated.access.roles_permissions` | `ESCALATED_ROLES_PERMISSIONS` |
| Two-factor authentication | `escalated.access.two_factor` | `ESCALATED_TWO_FACTOR` |
| Single sign-on | `escalated.access.sso` | `ESCALATED_SSO` |

## Roles & permissions

### What is enforced

With `ESCALATED_ROLES_PERMISSIONS=true`, every admin, agent and staff API route
needs a permission **in addition to** the host gate for that area. A user's
permissions are the union of their Escalated roles' permissions. Nothing else
grants one: passing the `escalated-admin` gate or having `is_admin` set gives
no permissions by itself. Give users who should have everything the `admin`
role.

- The route to permission map is `src/Support/RoutePermissions.php`. A route
  missing from it is refused, and a test checks every admin, agent and staff
  API route is in it.
- A status change needs `ticket.edit`, plus `ticket.close` when the new status
  is `resolved`, `closed` or `reopened`.
- Bulk actions need the permission of the action: `assign` needs
  `ticket.assign`, `delete` needs `ticket.delete`, the rest `ticket.edit`.
- Applying a macro needs `macro.view` and `ticket.edit`, plus the permission of
  each of its actions: `ticket.assign` to assign, `ticket.close` to resolve,
  close or reopen, `reply.create` to reply and `reply.create_internal` to add a
  note. If one is missing, the macro changes nothing. The same goes for an
  assignee who cannot see the ticket as the actions before the assignment leave
  it. An assignment runs after the macro's last department change.
- Creating a macro needs `macro.create`, plus `macro.manage` when it is shared.
  A request that leaves `is_shared` out creates a shared macro.
- A reply needs `reply.create` and an internal note `reply.create_internal`,
  also when the note is sent with `is_internal_note` through the staff API or
  the chat composer.
- API tokens act as their owner, so the staff API checks the owner's
  permissions as well as the token's abilities. An admin can create a token
  only for staff, and not for someone with permissions the admin lacks or
  whose permissions cannot be read; adding abilities to a token is checked the
  same way.
- The newsletter screens check `newsletters.manage` and `newsletters.send` only
  while the switch is on.
- Your own two-factor settings need no permission.
- Routes that plugins register are the plugin's to guard.

Failing a permission answers 403.

### Seeded roles

`PermissionSeeder` creates the permissions and three system roles:

| Role | Permissions |
|---|---|
| `admin` | all |
| `agent` | `ticket.*`, `reply.*`, `kb.view`, `report.view`, `macro.view`, `macro.create`, `tag.view`, `custom_field.view`, `audit.view` |
| `light_agent` | `ticket.view`, `reply.create`, `reply.create_internal`, `kb.view`, `macro.view`, `tag.view` |

Custom roles are made in **Admin > Roles**.

### Giving users roles

- From the command line:
  `php artisan escalated:roles:assign you@example.com admin` (email or ID,
  then the role slug).
- From the admin: `PUT {prefix}/admin/users/{user}/roles` with `role_ids`
  (needs `role.manage`; replaces the user's roles). You cannot remove your own
  `role.manage`. While the switch is on, the users page receives each user's
  `roles` (slugs) and a `roles` list of `{id, name, slug}`.

### Turning it on

1. Seed the permissions:
   `php artisan db:seed --class="Escalated\Laravel\Database\Seeders\PermissionSeeder"`.
2. Give every staff user a role, starting with yourself:
   `php artisan escalated:roles:assign you@example.com admin`.
3. Set `ESCALATED_ROLES_PERMISSIONS=true` (and `php artisan config:cache` if
   you cache config).

Staff without a role can still reach their personal screens and nothing else.

### Shared props

Every page gets `escalated.features.roles_permissions` (boolean) and
`escalated.permissions`: the user's slugs while on, `['*']` for staff while
off, `[]` for everyone else.

## Two-factor authentication

### What is enforced

With `ESCALATED_TWO_FACTOR=true`:

- **Enrolment.** Every staff user (agents too, not only admins) can set up
  TOTP at `{prefix}/admin/settings/two-factor` (`Admin/Settings/TwoFactor`):
  `setup` issues a 160-bit secret, an `otpauth://` URI and eight recovery
  codes; `confirm` takes a 6-digit code; `disable` takes a `code` or
  `recovery_code` and removes the enrolment. An unfinished setup is removed
  without one.
  Secrets and recovery codes are stored encrypted. TOTP is RFC 6238 (SHA-1,
  6 digits, 30 s) via `pragmarx/google2fa`, accepting one step of clock drift.
- **Challenge.** Escalated does not own your login form. After the host signs
  someone in, a staff user with a confirmed enrolment who opens any admin or
  agent route is redirected to `GET {prefix}/two-factor/challenge`, which
  renders the shared `Auth/TwoFactorChallenge` page (props: `action`,
  `error`). It posts `code` or `recovery_code` to
  `POST {prefix}/two-factor/challenge`. Success regenerates the session and
  returns to the page they asked for. JSON requests get 403 with
  `two_factor_required: true` instead of a redirect.
- The SDK plugins' admin pages and endpoints ask for the challenge too, and
  staff who have not passed it (or not enrolled while it is required) cannot
  join Escalated's private broadcast channels.
- Every login and logout (Laravel's `Login` / `Logout` events) clears the
  mark, so each new login is challenged. The mark is tied to the user ID.
- A code works once, also for requests at the same moment: its time step is recorded and that step or any earlier
  one is refused. Recovery codes are removed when used.
- The challenge and `disable` share a limit of 5 attempts a minute per user.
- **Required.** `ESCALATED_TWO_FACTOR_REQUIRED=true`, or the
  `two_factor_required` setting (Admin > Settings; the setting wins once
  saved), sends staff without an enrolment to the enrolment page, and they can
  use nothing else until they enrol. Shared prop `escalated.two_factor_required`
  is true for a user in that position.
- **Lost device.** `php artisan escalated:two-factor:reset you@example.com`
  removes a user's enrolment.
- The token API is not session-based and is not challenged.

While the switch is off, the enrolment and challenge routes answer 404 and
nobody is challenged. Enrolments are kept.

### Turning it on

1. Run `php artisan migrate` (adds `two_factor.last_used_step`).
2. Set `ESCALATED_TWO_FACTOR=true`. Anyone who enrolled while it was not
   enforced is challenged from their next visit.
3. Optionally require it, after telling your staff.

## Single sign-on

### The SAML toolkit

`onelogin/php-saml` is optional in this version, which Composer selects where
1.9.30 cannot be installed: on PHP 8.2 or with phpseclib 4.

**Before updating Escalated**, add the SAML toolkit to the application's
production requirements. Composer can remove it during an update if only
Escalated required it. OAuth, JWT and sites with SSO disabled need no change.

```sh
composer require "onelogin/php-saml:^4.3"
```

Commit both Composer files. Keep a tested administrator recovery account
available. In staging, install the updated lockfile with `composer install --no-dev`,
check `composer show onelogin/php-saml`, restart long-running workers and
verify metadata and a full sign-in before deploying. Check the SSO settings
page for warnings. The shared UI shows availability from version 0.12.15.

Applications without SAML can use phpseclib 3 or 4. The current SAML toolkit
requires phpseclib 3 through its XML library, whose security releases need PHP
8.3. If Composer reports a conflict,
keep the existing working dependency set until compatible versions are available.

If the toolkit is missing, SAML sign-in and callbacks are refused and metadata
returns 503. Escalated retains the provider and settings. Restore the toolkit
and restart the application to resume SAML, or use an authorized administrator
account to select another provider or turn SSO off. No automatic fallback occurs.

### What is enforced

With `ESCALATED_SSO=true`, users sign in at `GET {prefix}/sso/login` through
the provider chosen in **Admin > Settings > SSO** (`sso_provider`: `saml`,
`oauth` or `jwt`). With `none`, and for any provider other than the chosen
one, the sign-in routes answer 404.

| Route | Name | Use |
|---|---|---|
| `GET sso/login` | `escalated.sso.login` | Start sign-in |
| `GET sso/saml/metadata` | `escalated.sso.saml.metadata` | SP metadata; its URL is the default SP entity ID |
| `POST sso/saml/acs` | `escalated.sso.saml.acs` | SAML assertion consumer (HTTP-POST) |
| `GET sso/complete` | `escalated.sso.complete` | Finish a SAML or JWT sign-in in the browser that started it |
| `GET sso/oauth/callback` | `escalated.sso.oauth.callback` | OAuth 2 / OIDC redirect URI |
| `GET\|POST sso/jwt/callback` | `escalated.sso.jwt.callback` | JWT hand-off (`jwt` parameter) |

The SSO settings page receives these as `endpoints` to give the IdP.

**SAML** (`onelogin/php-saml`, strict). Refused unless: the IdP certificate is
configured; the **assertion** is signed by it (a signed Response alone is not
enough; `KeyInfo` keys are ignored); there is exactly one assertion and it is
not encrypted; `Issuer` is `sso_entity_id`; `Audience` includes the SP entity
ID; `Destination` and the bearer `Recipient` are the ACS URL (as configured,
not as forwarded by a proxy); the validity windows hold (php-saml allows 180
seconds of drift); `InResponseTo` names an AuthnRequest this install issued in
the last 10 minutes, used once (IdP-initiated responses only with
`escalated.sso.allow_idp_initiated`); and the assertion ID has not been used
before. Request and assertion IDs are kept in `escalated_sso_message_ids`.

The user is signed in only in the browser that opened `sso/login`. The IdP's
cross-site POST does not carry a SameSite=Lax session cookie, so the ACS
redirects to `sso/complete` with the checked identity, encrypted and valid for
two minutes, and that page looks for the cookie `sso/login` set for that
request. The assertion's `SubjectConfirmationData` must name the request in
`InResponseTo`, unless the whole Response is signed.
IdP-initiated responses answer no request, so they are not tied to a browser.

**OAuth 2 / OIDC** (`league/oauth2-client`). Authorization-code flow with a
single-use `state` in the session and PKCE `S256`. The code is exchanged at
the token URL server to server and the profile read from the userinfo URL.

**JWT** (`firebase/php-jwt`). The IdP sends the user back to the callback with
`jwt`. The algorithm is pinned to `sso_jwt_algorithm` (HS* with the secret,
RS* with the public key in the same field), so `alg: none` and algorithm
switching fail. `exp`, `aud` (= `escalated.sso.jwt_audience`, default
`app.url`) and `jti` are required; a `jti` works once.

OAuth profiles and JWTs whose `email_verified` is anything but true are refused.
Many providers do not send it, and then the email is taken as it is: only use a
provider that lets nobody enter an address that is not theirs.

Set `ESCALATED_SSO_JWT_REQUIRE_STATE=true` to sign in only in the browser that
opened `sso/login`, as SAML does. `return_to` then carries a `state` parameter,
and the IdP must keep it when it adds `jwt`. Test that before turning it on:
sign-ins without it are refused, including those that start at the IdP. It is
recommended wherever the IdP supports it.

### Users and roles

- The email comes from `sso_attr_email` (SAML falls back to an email-shaped
  NameID), the name from `sso_attr_name`, the role from `sso_attr_role`.
- The email is matched to a host user case-insensitively. One that matches
  several users, in different letter case, is refused. An unknown email is
  refused unless `escalated.sso.create_users` is on, which creates the user
  with an unusable random password. In tenant mode the new user is kept only if
  your application gives it access to the tenant while it is saved (in a model
  observer, for example); otherwise the sign-in is refused.
- With roles & permissions on and `escalated.sso.sync_roles` on, a role value
  naming an Escalated role slug replaces the user's roles; unknown values
  change nothing. SSO never changes the host's admin or agent gates.
- The user is signed in on `escalated.sso.guard` (default guard), the session
  is regenerated, and they land on `escalated.sso.redirect_to` or their
  dashboard. With two-factor on, they still pass the challenge.
- Refusals answer 403 with a generic message; the reason is logged.

Escalated does not switch off the host's password login.

### Turning it on

1. Run `php artisan migrate` (creates `escalated_sso_message_ids`).
2. Set `ESCALATED_SSO=true`, choose the provider in Admin > Settings > SSO and
   give the IdP the endpoints shown there. SAML needs the IdP certificate.
3. Decide on `create_users` and `sync_roles`.


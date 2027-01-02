# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.9.29.1] - 2027-01-01

The same as 1.9.30, with all its fixes, for applications that cannot install that version: those on PHP 8.2 or phpseclib 4. The SAML toolkit is optional here. Composer selects this version by itself where 1.9.30 cannot be installed.

- **For SAML sign-in, require the toolkit in the application before updating**, or Composer can remove it: `composer require "onelogin/php-saml:^4.3"`. It needs phpseclib 3, and its current security releases need PHP 8.3.

## [1.9.30] - 2027-01-01

### Security

- Changing a password on the user model signs the user out of the mobile API, as a password reset already did.
- A JWT with `email_verified: false` is refused, as an OAuth profile already was. For both, any value but true now counts as not verified.
- Agent and admin pages receive only the key, name, email, avatar and online state of users, and the name of a requester's organization, not every column of the host's user table. If your own versions of the pages read more, add the fields to `escalated.page_user_fields`.

### Fixed

- Newsletters are sent. Every mail failed on its `Message-ID` header and was retried until it was marked failed.
- SAML and JWT sign-in work in tenant mode. Every attempt was refused.
- In tenant mode, SSO refuses a user whose access to the tenant ended. They were signed in, and then refused on every page.
- In tenant mode, SSO with `create_users` on refuses a new user the host gives no access to the tenant. It created an account that could open nothing, and failed with a server error when the email belonged to another tenant's user.
- A contact who unsubscribes, or whose address bounces or complains, while a newsletter is being sent no longer receives it, also when another contact has the same address in other letter case. The delivery is marked suppressed.
- SendGrid bounces are recorded as permanent and temporary the right way round. Addresses that do not exist kept receiving newsletters, and ones blocked for a moment stopped.
- Postmark and Amazon SES bounces, complaints, opens and clicks are matched to their newsletter mail. They were looked up by the provider's own message ID, which never matched.

## [1.9.29] - 2027-01-01

### Security

- Amazon SES webhooks, for inbound mail and for newsletter events, accept only the three message types Amazon SNS sends. Any other type is refused. Sites that receive mail or newsletter events through Amazon SES should update. Found and fixed by @iefken.

## [1.9.28] - 2026-12-30

### Security

- With roles and permissions on, a staff reply sent by email needs `reply.create`, and a `#note` needs `reply.create_internal`, as in the panel.
- Live chats in the shared page data, and the ticket and chat broadcast channels, are only for staff with `ticket.view`. The page data also waits for the second factor.
- Changing the template or list of a scheduled newsletter needs `newsletters.send`.
- An internal note can no longer be split into a ticket.
- Admin chat actions and the `chat.{id}` channel honor host ticket policies.
- Plugin menu items and widgets meant for agents are sent to staff only. A dashboard widget without a `section` or `target` counts as one for agents.
- With a marketplace public key configured, plugin uploads in the admin panel and `escalated:plugin install` are refused, because neither checks a signature. Use `escalated:plugin:install`.
- An uploaded plugin ZIP must contain a single folder.
- The customer portal is limited to 10 new tickets and 30 replies a minute per user (`escalated.customer_rate_limits`), sign-in with SSO to 120 starts a minute per address, and refused tokens on the staff API and MCP endpoint are limited per address.
- With roles & permissions on, tickets and chats are assigned only to staff who have `ticket.view`, and an agent's chat lists leave out tickets the host's policy keeps from them.

### Fixed

- A newsletter paused because too many addresses bounced stops sending. Its remaining mail went out before. Two overlapping runs no longer mail the same person twice.
- Mail received through Amazon SES without a parsed sender takes it from the `From` header, never from the envelope address.
- Importing a newsletter list finds an existing contact whatever the letter case, so an opt-out is kept.
- Plugin uploads work when the default disk is not `storage/app`, and leave no file behind when they fail.

## [1.9.27] - 2026-12-29

### Security

- The chat widget keeps only known-safe HTML elements and attributes in replies and knowledge base articles. The bundle is built from `@escalated-dev/escalated` 0.12.16.

### Changed

- `escalated:install` no longer runs migrations unless asked. The prompt now defaults to No, and in production a second confirmation is needed before it runs `migrate --force`. Non-interactive runs still skip migrations; pass the new `--migrate` option to run them. See [Run Migrations](docs/installation.md#run-migrations).
- Security: workflow conditions read only the requester and department fields listed in `escalated.workflows.condition_fields`, never hidden attributes.
- Security: tickets and chats, whether assigned, transferred or routed automatically, go only to staff who can see the ticket, and only they can accept a waiting chat. A chat nobody can take stays waiting. Assignees and followers who are no longer staff are not notified.
- Security: the agent and admin panels and bulk actions honor host ticket policies, as the staff API and MCP server do.
- Security: a macro is refused, and changes nothing, when the user lacks permission for one of its actions or its assignee cannot see the ticket. An assignment in a macro runs after its department changes.
- Security: merging a ticket offers and accepts only tickets the user may view.
- Security: ticket links show and accept only tickets the user may view. Links to deleted tickets are no longer listed.
- Security: with roles and permissions on, shared macros need `macro.manage`, and notes sent through the API or chat need `reply.create_internal`.
- Security: changing the IMAP server in Settings asks for the password again, and the settings are saved together or, when one cannot be saved, not at all. Secrets in refused settings are not kept in the session.
- Security: notes, side conversations and ticket links can be changed only through their own ticket.
- Ticket lists return at most 100 tickets per page.
- Unsnoozing a ticket keeps a status set while it was snoozed.
- A waiting chat goes to one agent when two accept it at once.
- A workflow that applies a macro runs the macro's assignments after its department changes, as agents' macros do.
- Accepting or transferring a chat saves the chat and its ticket together and sends one ticket update, or answers 422 and changes nothing when either cannot be saved.
- Automatic assignment and chat routing count all of an agent's tickets and chats, including ones the signed-in user cannot see. Chats of deleted tickets no longer count.
- Snoozing a ticket from the admin panel works again.

### Fixed

- An unanswered live chat that becomes an ordinary ticket now sends the requester or guest the new-ticket email that was muted while the chat was live. It is sent once, by email only, whenever a chat ticket leaves Live for any status other than resolved or closed, including `escalated:cleanup-abandoned-chats`.
- Security: changing the email through the mobile API needs the current password and marks the new address unverified.
- Security: mail from the address of an unverified account opens a guest ticket when the user model requires verification, also when it replies to one of that account's tickets.
- Security: API tokens can only be created for staff and, with roles on, not for someone with permissions the creator lacks.
- Security: two-factor also covers SDK plugin pages and endpoints, and the private broadcast channels.
- Security: failed mobile sign-ins are limited per email, and unknown addresses take the same work.
- Security: two-factor and recovery codes work once, also for simultaneous requests.
- Security: turning two-factor off needs an authenticator or recovery code. Refused codes are no longer kept in the session.
- Security: a SAML sign-in finishes only in the browser that started it, and then opens the page the user first asked for. `ESCALATED_SSO_JWT_REQUIRE_STATE` does the same for JWT, when the identity provider keeps the `state` in `return_to`.
- Security: a password reset signs the user out of the mobile API, including a sign-in or token refresh in progress. A refresh now keeps the token's id.
- Email addresses are unique whatever their letter case in the mobile API, and SSO refuses an email that matches several users.
- Signed-in mobile requests are rate limited per token instead of per IP. Mobile registration fires Laravel's `Registered` event.
- Chats waiting in a queue (offline behaviour `queue`) no longer wait forever after the visitor leaves. Once the visitor has not been seen for `escalated.chat.abandoned_timeout_minutes` (default 10), `escalated:cleanup-abandoned-chats` turns the chat into an open ticket, so later replies are emailed. The command now reads that setting instead of a fixed 10 minutes.
- Security: the customer ticket list sends only the fields its page shows.
- Security: ticket channel broadcasts no longer include staff ids or escalation reasons.
- Security: the mobile knowledge base requires a valid API token while the knowledge base is not public.
- Security: mentions are read only in staff replies and parsed in linear time. Ticket descriptions and replies are limited to 65,535 characters.
- Security: per-client limits count an IPv6 client by its /64 network.
- Security: guest uploads accept the same file types as customer uploads.
- Customer and guest forms accept only active departments, and the widget only those it offers.
- Mobile knowledge base pages are limited to 100 articles. Mobile attachments show their original file name.
- Article feedback counts once per reader, and a chat can be rated once.
- Customer and guest ticket pages no longer show automated replies under the requester's name. They show "Support", and no name when the author of a signed-in customer's reply was not recorded.
- Require `onelogin/php-saml` again. In 1.9.25 and 1.9.26 it was only suggested, so `composer update` could remove it and stop SAML sign-in on sites that had not required it themselves. Updating installs it again; no configuration change is needed.
- Security: inbound HTML email is reduced to an allowlist of tags, attributes, styles and URL schemes.
- Security: the sender address is read outside quoted names and comments. A message with several senders is treated as unidentified, on IMAP and Postmark too, and its ticket is not assigned to the shared guest account, so that account is not sent its mail.
- Security: ticket text appears literally in notification emails instead of being read as Markdown.
- `escalated:poll-imap` applies `--limit` before downloading, marks mail read only after recording it, and leaves it unread on `--dry-run`. One run at a time polls a mailbox, and the record of a message that could not be read names its UID and UIDVALIDITY. It fails when it loses its hold on the mailbox or the cache store does not accept it, rejects a `--limit` below 1, and records a message it could not download completely as failed.
- Staff API `POST /tickets/{reference}/macro` answers 404 for an unknown macro, as it already did for another agent's private macro and as staff API contract v1 says. It answered 422, which told a caller which private macro ids exist. A missing or non-integer `macro_id` is still 422.
- Security: SSO secrets, AI provider keys and webhook secrets in refused settings are not kept in the session.
- The chat widget no longer shows automated replies as the visitor's.
- A chat that has ended can no longer be transferred from the admin panel.
- A workflow that applies a macro adds the macro's tags. It looked them up by name, but macros store their ids.
- The unsubscribe limit counts an IPv6 client by its /64 network.
- Security: newsletter provider webhooks are verified, and refused until their key is configured.
- Security: newsletter click links are signed and redirect only to links in the newsletter. Previews, test mails and the "view in browser" page have direct links.
- Security: workflow webhooks connect to the address that was checked. Without the PHP curl extension, webhooks to a host name are not sent and a warning is logged.
- Security: plugin installs require a valid signature when a public key is configured.
- Security: newsletters that are sending or sent can no longer be changed, and changing a scheduled one needs the send permission.
- Security: CSV exports write formula-like text as text.
- `escalated:purge-expired` also removes attachment files, and the addresses, subject and text of logged inbound emails and Slack messages. It keeps files another attachment still uses, and tickets reopened or restored while it runs.
- `escalated:newsletters:dispatch` leaves a newsletter scheduled when its deliveries cannot be created, sends the others, and exits with a failure.
- One-click unsubscribe is excluded from CSRF checks on Laravel 13.

### Upgrading

- Published copies of the notification email views keep their old behaviour. Wrap ticket text in `Escalated\Laravel\Mail\MarkdownText` as the package views do, or publish them again.
- The SAML toolkit needs phpseclib 3. Applications that require phpseclib 4 stay on 1.9.26 until a compatible toolkit is released. See [the SAML toolkit](docs/access-control.md#the-saml-toolkit).
- Workflows that test other requester or department fields, such as `requester.plan`, must list them in `escalated.workflows.condition_fields`. Until then the condition reads them as empty.
- With department visibility on, a workflow that assigns a ticket and then moves it must move it first, or an agent who cannot see it yet is not assigned.
- With roles and permissions on, give API tokens and chat agents that write notes `reply.create_internal`.
- Custom ticket policies now also apply in the agent and admin panels, and an agent whose `view` they deny is not assigned the ticket.
- With roles and permissions on, applying a macro needs the permission of each of its actions, such as `ticket.close` for one that closes the ticket.
- Custom Echo listeners on ticket channels no longer receive `agent_id`, `causer_id`, `assigned_to` or `reason`, and get a null `author_id` for staff replies. Reload the ticket instead. Custom customer list pages receive only the fields of the shared page.
- Mobile apps must send `current_password` when they change the email, and handle a 429 on login and profile. See [mobile API accounts and limits](docs/configuration.md#mobile-api-accounts-and-limits).
- User models that implement `MustVerifyEmail` need a working verification route, because mobile registration and email changes now send that mail. Until a user has verified, their emailed replies open guest tickets.
- Accounts whose emails differ only in letter case must be merged before those users can use SSO.
- Mobile clients must send their token to read a private knowledge base.
- Update `@escalated-dev/escalated` to 0.12.16 and republish its assets together with this version. Older ones do not ask for the code that turning two-factor off now needs.
- Run the migrations (one new index on the attachments table), and rebuild the route cache if you use one (`php artisan route:cache`).
- `escalated:poll-imap` needs a cache store with locks, and servers that poll the same mailbox must share it. It can now exit with a failure, and `--limit` must be at least 1.
- Mobile registration and email changes need a cache store with locks.
- Admins who are admitted only by the host's login must be in `agent_scope` to be assigned tickets and chats.
- Accepting or transferring a chat can answer 422, and model observers on `ChatSession` now run then.
- `rateChat()` returns whether the rating was stored.
- Keep your old `APP_KEY` in `APP_PREVIOUS_KEYS` when you change it.
- Classes that extend `ImapAdapter` receive message UIDs and may need to catch `MailboxLostException`.
- SAML answers to a sign-in started at Escalated must name the request in the assertion's `SubjectConfirmationData` (`InResponseTo`), as SAML requires, unless the whole response is signed.
- Newsletter provider webhooks answer 403 until you set the provider's key, so bounces and complaints are not recorded before that. Add the `newsletters.webhooks` block to a published config. For SES, turn off raw message delivery on the SNS topic. See [newsletters](docs/newsletters.md).
- Webhooks to a host name need the PHP curl extension.

## [1.9.26] - 2026-12-18

### Added

- Read inbound SES messages stored in S3, including attachments. Set `ESCALATED_SES_S3_BUCKET` to opt in. Only the configured bucket is read. A failed or incomplete read returns HTTP 500 so SNS can retry. See the [inbound email guide](https://github.com/escalated-dev/escalated-laravel/blob/v1.9.26/docs/inbound-email.md).

### Fixed

- Decode inline Base64 SES messages before parsing MIME.
- Live chat openings and messages no longer send ticket emails to requesters, guests, assignees or followers. In-app notifications continue, and email resumes for replies after the chat ends.
- Staff ticket emails and mentions now open the agent panel. Requesters still open their own tickets in the customer portal, even if they also work as agents.

### Upgrading

- This patch adds no database migrations.
- Use `@escalated-dev/escalated` 0.12.14 or later for shared pages.
- SES requires verified SNS signatures. Review staff visibility before enabling mentions. Deactivated staff lose token access. MCP tokens cannot download attachments, and ticket email excludes internal notes.
- Laravel uses configured notification channels. The shared frontend exposes `notify_agents_by_email` and `notify_requesters_by_email` on backends that support them. Workflow `send_notification` sends mail to the assignee and staff followers.
- S3 retrieval stays off unless you configure a bucket. Allow the reader to access only the mail prefix.
- AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) remain off by default. Each has its own admin setting.
- For SAML, keep `onelogin/php-saml:^4.3` as a direct Composer requirement in the host application.

## [1.9.25] - 2026-12-16

### Changed

- **SAML users must run `composer require "onelogin/php-saml:^4.3"` before upgrading.** Commit the application manifest and lockfile together. Composer can remove the toolkit if it remains an indirect dependency. Follow the [SAML upgrade steps](https://github.com/escalated-dev/escalated-laravel/blob/v1.9.25/docs/access-control.md#upgrading-a-saml-installation-to-1925) and verify sign-in before deployment.
- Applications using OAuth, JWT or no SSO can now install with phpseclib 3 or 4. SAML still needs phpseclib 3. Missing SAML support blocks sign-in while preserving settings for recovery.

## [1.9.24] - 2026-12-14

### Fixed

- Keep the opening message visible in MCP ticket conversations with more than 100 replies and notes.
- Reserve staff reply addresses even when email replies are disabled. A rejected reply cannot open a new customer ticket.
- Apply host staff permissions to REST and MCP actions when built-in roles are off.
- Run the shared staff, email, MCP and page checks against the demo. The browser check saves an admin setting and verifies it after reload.

### Upgrading

- No new migrations since 1.9.23.
- Use `@escalated-dev/escalated` 0.12.14 or later for the shared admin and agent pages.
- AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) remain off by default. Enable each separately in admin settings.
- SES requires verified SNS signatures. Review staff visibility before enabling mentions. Deactivated staff lose token access. MCP tokens cannot download attachments, and ticket email excludes internal notes.
- Laravel uses configured notification channels. The shared frontend exposes `notify_agents_by_email` and `notify_requesters_by_email` on backends that support them. Workflow `send_notification` sends mail to the assignee and staff followers.

## [1.9.23] - 2026-12-13

### Fixed

- Inbound mail with an empty Message-ID now opens a separate ticket for each distinct delivery. Identified provider retries continue to reuse the existing receipt.
- SES mail without sender authentication verdicts now reports `authentication_not_configured` even when a trusted header server is configured. The message is still rejected.
- AI assist stops reading provider responses at 8 MiB and reports an error if the response exceeds that limit.
- The Laravel demo registers its named routes with Vue. A browser regression test opens AI settings, saves a change and verifies it after reload against the shared frontend.

### Upgrading

- This patch uses the same database schema and minimum shared frontend version (`@escalated-dev/escalated` 0.12.14) as 1.9.22. AI assist (`ai_enabled`), MCP (`mcp_enabled`) and agent replies by email (`agent_replies_enabled`) remain opt-in.
- When upgrading from 1.9.21 or earlier, follow the migration, mail delivery and token access notes under 1.9.22.

## [1.9.22] - 2026-12-12

### Upgrading

- Use `@escalated-dev/escalated` 0.12.14 or later for the new settings and agent pages. Run `php artisan migrate` to copy customized ticket defaults into settings and create the AI connection and request tables.
- AI assist (`ai_enabled`), the MCP server (`mcp_enabled`) and staff replies by email (`agent_replies_enabled`) are off by default. Admins can enable each independently in Settings.
- Review notification delivery before upgrading. Laravel uses its configured notification channels. The shared frontend also supports `notify_agents_by_email` and `notify_requesters_by_email` on backends that expose them. In Laravel, existing workflow `send_notification` actions now email staff.
- Staff tokens follow the host's current staff gates. MCP credentials cannot download attachments. Mention recipients must be staff with ticket access, and notification email excludes internal note text. AI prompts also fence spaced and entity-encoded ticket and draft delimiters.

### Added
- **AI assist (off by default).** Agents can draft a reply, summarize a ticket and rewrite their own text with an AI provider the admin connects. Suggest reply puts a draft in the composer and never sends it; Summarize is shown on demand and not saved; Rewrite improves, shortens, changes the tone, proofreads or translates the composer text. Admins add connections under **Settings > AI assist**: an `openai_compatible` driver (OpenAI, OpenRouter, Google Gemini, Mistral, Groq, DeepSeek, xAI, Ollama, LM Studio, Azure and other compatible servers) and a native `anthropic` driver, both on Laravel's HTTP client with no provider SDK. API keys are encrypted, never sent back to the browser, and never sent to a different server without being typed again. Settings (`ai_*`, with `config('escalated.ai')` as the fallback) cover the feature switches, the admin's instructions, whether internal notes, the customer's email and knowledge base articles are sent, output tokens, temperature, a per-agent rate limit and whether request text is logged (encrypted). Ticket text is passed as data the model is told not to obey. Every request is logged with tokens and duration; the admin page shows the last 100. New tables `ai_connections` and `ai_requests` (additive migrations); the agent ticket page gets an `ai` prop that is null while the feature is off, and the new routes answer 404 until it is on. See `docs/ai-assist.md`.
- **MCP server: connect an AI assistant.** Agents can connect Claude Code, Claude Desktop, Cursor, VS Code and other MCP clients to work tickets as themselves, at `{api_prefix}/mcp` (`escalated.api.mcp`; Streamable HTTP, stateless JSON-RPC 2.0, protocol revisions 2025-06-18 and 2025-03-26). Tools: `list_tickets`, `get_ticket`, `search_knowledge_base`, `list_canned_responses`, `add_internal_note`, `update_ticket` and, only when an admin allows it, `reply_to_customer`. Tools respect ticket visibility, department scoping, the ticket policy and roles and permissions, and write through the same services as the agent UI; replies and notes made this way carry `metadata.source = "mcp"`. Off by default: until an admin turns it on (Admin > Settings > MCP server: `mcp_enabled`, `mcp_allow_customer_replies` off, `mcp_allow_ticket_updates` on; config fallback `escalated.mcp.*`), the endpoint and the new agent routes answer 404. It does not need `escalated.api.enabled`. See docs/mcp.md.
- **"Connect an AI assistant" agent page** (`GET /{prefix}/agent/ai-assistants`, `escalated.agent.mcp.*`): creates a token (kind `mcp`, ability `agent`, named `MCP: <name>`) shown once with client instructions, lists the agent's connections with last-used times and revokes them. Its URL is shared to agents as `escalated.mcp_connect_url` while MCP is on. The admin settings page gets an optional `setting_pages` prop linking to Admin > Settings > MCP server.
- **Agent reply by email** (off by default; `escalated.inbound_email.agent_replies.enabled`, `ESCALATED_AGENT_EMAIL_REPLIES`). Needs `escalated.email.inbound_secret`. A staff member's notifications carry a Reply-To bound to them, `reply+{ticketId}.a{userId}.{mac16}@{domain}`, and their reply from their own mailbox posts on the ticket as them and is emailed to the customer as usual. It is accepted only when the address MAC verifies, `From` is the user's stored email, the user is still staff and may see the ticket (department and account scoping apply), the sender domain is allowed (`agent_replies.allowed_domains`) and, by default, sender authentication passes (DMARC, or aligned SPF and DKIM; `agent_replies.require_authentication`). Otherwise the message is stored with status `rejected` and a reason, logged, and the staff member is told at their stored address (at most three notices an hour; `agent_replies.notify_on_rejection`). A forged address is rejected without a notice. A first line of `#note` saves the reply as an internal note. See docs/agent-email-replies.md.
- **Sender authentication on inbound mail.** `InboundMessage::$authentication` holds SPF, DKIM and DMARC results: from the SES receipt verdicts, and from the first `Authentication-Results` header for Postmark, Mailgun and IMAP. A header result counts only when its authserv-id is listed in `agent_replies.trusted_authserv_ids` (`ESCALATED_AGENT_EMAIL_REPLIES_TRUSTED_AUTHSERV_IDS`); with the list empty, agent replies through those adapters are rejected as `authentication_not_configured` while authentication is required. SES verdicts need no list.
- **`inbound_email.reopen_on_reply`**, with `requester` (default `always`, as before) and `agent` (default `never`): `always`, `resolved_only` (reopen a resolved ticket, leave a closed one) or `never`.
- **Quoted history is cut** from agent replies by email, and from requester replies when `inbound_email.strip_quoted_requester_replies` is on (default off). Cuts at a new "##- Reply above this line -##" marker, Outlook's From/Sent block, "On ... wrote:" and "-----Original Message-----". The marker is added to notifications only while one of these options is on.
- **Admin settings** for all of the above on Admin > Settings > Inbound email (with the shared frontend that renders them). A saved value wins over config. The agent reply switches are hidden, with a note, while no inbound secret is set.

### Changed
- Staff API tokens of kind `mcp` are refused (403) everywhere but the MCP endpoint and `auth/revoke`. No existing token has that kind.
- `NotificationThreading::applyAnchor()` and `applyThread()` take an optional notifiable, and every package notification passes it. With agent replies off the Reply-To is unchanged.
- **Guest requesters are mailed.** Guests (unknown email senders, widget and guest-form submitters) now get the new-ticket confirmation, agent replies and status changes at their guest email, which links to the guest lookup page. In `guest_user` mode the shared guest account is no longer mailed on the guest's behalf. Guests are not mailed their own replies, internal notes or each line of a live chat. Installs with guest tickets will start sending this mail after upgrading.
- **First response is recorded only for an agent's public reply.** A workflow auto-acknowledgement or a guest's own emailed reply no longer meets the first-response SLA.
- **The saved ticket settings now apply.** `allow_customer_close`, `auto_close_resolved_after_days`, `max_attachments_per_reply` and `max_attachment_size_kb` from Admin > Settings win over `config('escalated.tickets.*')`, which stays the fallback; before, the saved values were shown but never used, and the per-reply attachment limit was not enforced. A migration copies a customised config value into the setting while the row still holds the seeded default, so the value in effect does not change on upgrade.
- **Portal, mobile and guest replies reopen** a resolved or closed ticket the way an emailed requester reply does (left alone when the transitions refuse it). Guest replies on a closed ticket are still refused.
- **Workflow `send_notification` actions send mail.** They only wrote a log line before; they now email the ticket's assignee and the staff following it (never customers). Existing workflows with this action will start sending mail after upgrading.
- **Workflow round-robin and least-busy assignment** pick from the same pool as automatic assignment: agents of the ticket's department who can see it, or, for a ticket with no department, staff who can see it.
- **Scheduled sweeps do not double-act.** Automations and delayed workflow steps claim their row before acting, the recurring commands run `withoutOverlapping()` with locks that expire on the command's cadence (10 to 60 minutes instead of a day) and `onOneServer()`, and delayed steps of a deactivated workflow are cancelled.

### Fixed
- **@-mentions only notify staff who can see the ticket.** A mention in an internal note or an agent reply now creates a mention and sends the "you were mentioned" email and in-app notification only to agents and admins (under the `escalated-agent` / `escalated-admin` gates) who can see the ticket under `escalated.visibility` and account scoping. Before, under the default visibility (`all`), any user whose name or email matched a handle was notified, so a requester or other customer named in a note got an email with the ticket reference, subject and link (not the note text). The same applied to public replies: a requester named in one now gets only the usual reply email, and other non-staff users get nothing.
- **Customer ticket links work with any reference prefix.** The portal route only matched upper-case prefixes, so a prefix such as `Help` or `HD2` gave customers a 404; and `LocalDriver::getTicket()` now looks up any non-numeric value as a reference.
- **SES:** SNS notifications signed with `SignatureVersion` 2 (SHA256, a topic setting) are accepted; only version 1 verified before, so such topics were rejected. An unknown version is refused. The signing certificate and `SubscribeURL` must be plain https URLs on `sns.<region>.amazonaws.com` (no user info, no port), and those requests time out after 10 seconds and do not follow redirects.
- **Inbound email attachments:** a new ticket opened by email from a registered user now keeps the email's attachments. Only guest tickets and replies stored them before.
- **Auto-replies:** inbound mail marked as automatic (`Auto-Submitted` other than `no`, `Precedence` bulk, junk or auto_reply, `X-Autoreply`, `X-Autorespond`) is logged with status `ignored` and no longer opens a ticket, adds a reply or reopens a resolved or closed ticket. `Precedence: list` alone does not count, so mail through Google Groups and list forwarders still opens tickets. System notifications (new ticket, status, assignment, SLA, escalation, and replies written by a workflow or the system) now send `Auto-Submitted: auto-generated` so out-of-office responders do not answer them; replies written by agents, customers or guests do not. `escalated:poll-imap` counts ignored mail as handled.
- **Mailgun:** the sender comes from the `from` field (the From header), not `sender` (the envelope address, which lists and forwarders rewrite). An empty subject no longer fails the webhook with a 500.
- **Inbound redeliveries:** a provider retry of a Message-ID already logged now returns the existing record instead of failing with a 500. A retry is processed again only when the earlier attempt failed, or stayed pending for more than ten minutes, before creating a ticket or reply; the ticket and reply are recorded on the inbound email as soon as they exist, so a retry never opens a second ticket.

## [1.9.21] - 2026-11-27

The staff REST API now follows contract v1, and a browser extension can sign agents in. The API stays off by default (`escalated.api.enabled`); nothing here changes an install that leaves it off.

### Added
- **`GET {api_prefix}/meta`.** Public discovery endpoint (no token, 60 a minute): `api_version`, `backend`, the `features` this install serves, `connect_url` and `web_url_template` as absolute URLs on the API's origin, plus `backend_version` when a valid token is sent. An invalid or expired token gets the public answer, never a 401. Responses carry `Vary: Authorization` and `Cache-Control: no-store`. `auth.exchange` is listed, and `connect_url` set, only while the connect page exists; `realtime` only while broadcasting is on.
- **`POST {api_prefix}/auth/exchange`.** Trades a one-time code from the connect page and its PKCE verifier (S256 only) for an agent token. No token needed; 10 a minute per IP. Codes live 60 seconds, are single use and stored hashed; presenting a used code revokes the token it issued. Every code failure is the same `400 {message: "Invalid or expired code."}`. Extension tokens get the `agent` ability, the name `Browser extension (<client_name>)`, kind `browser_extension` and the extension ID.
- **`POST {api_prefix}/auth/revoke`.** Any valid token can delete itself (204).
- **`updated_since` on `GET {api_prefix}/tickets`.** An ISO 8601 timestamp; returns tickets updated at or after it (compared in the app timezone).
- **`open` filter on `GET {api_prefix}/tickets`.** `open=1` returns tickets in any open-family status, which is every status except resolved and closed. It combines with the other filters, `open=0` is the same as leaving it out, and `tickets.open_filter` is listed in `GET /meta`.
- **`last_customer_reply_at` on tickets** in the list and on ticket show: when the customer last wrote, or null.
- **Browser extension connect page (staff API contract v1).** While the REST API is on, agents approve the browser extension at `GET /{prefix}/agent/connect-extension` (`escalated.agent.extension.connect`, advertised as `connect_url` in `GET /meta`). Approve issues a 60 second one-time code and sends the browser back to the extension's `redirect_uri`; Deny sends it back with `error=access_denied`. The page checks `redirect_uri` as a whole string and shows an error, never a redirect, when it is invalid or too long to store (over 255 characters, or an install pattern's extension ID over 32); a `state` over 512 characters is `invalid_request`. It never approves without a click, and carries `Content-Security-Policy: frame-ancestors 'none'` and `X-Frame-Options: DENY`. See docs/browser-extension.md.
- **Browser extensions page.** Agents list and revoke their own extension tokens at `GET /{prefix}/agent/browser-extensions` (`escalated.agent.extensions.index`, `escalated.agent.extensions.destroy`). Its URL is shared to agents as `escalated.browser_extensions_url` so the agent rail links to it. The admin API tokens page now sends each token's `kind` and `extension_id`, so an admin sees which tokens belong to an extension and can revoke them.
- **Config keys.** `escalated.api.extension_redirect_patterns` (default `[]`) accepts other browsers' redirect URIs; each pattern must match the whole `redirect_uri`. `escalated.api.extension_token_expiry_days` (default null) sets the extension token lifetime.
- **Conformance CI.** A `staff-api-conformance` workflow starts the demo stack with the API on, seeds a fixture (`escalated:conformance-seed`) and runs the shared staff API contract suite against it.

### Changed
These affect staff API clients only.
- Macros return `actions`; `steps` is still sent for clients written against 1.9.20.
- An unknown report export type answers 404 instead of failing.
- A status change the install's transition table refuses answers 422 with `errors.status`; setting the status a ticket already has is a 200 no-op. An error raised after a valid change (by a listener, webhook or workflow) is no longer reported as a refused transition.
- Ticket lists break `created_at` ties by id in the sort direction, so pages do not repeat or drop tickets. The web and mobile lists do the same.
- A ticket with no type is emitted as `ticket_type: "question"`.
- `is_following`, `followers_count` and `sla_breached` are always present on ticket show.
- Report summary counts (`by_status`, `by_priority`) are integers on every database.
- A customer reply now moves the ticket's `updated_at` along with its last customer activity, so `updated_since` finds tickets with new customer replies.
- `ApiToken::createToken()` writes `kind` and `extension_id` only when they are set, so admin and mobile tokens keep working on an install that has not yet run the new migrations.

### Upgrading
- Publish and run the two new migrations (they add `kind` and `extension_id` to `escalated_api_tokens` and create `escalated_api_token_codes`):
  `php artisan vendor:publish --tag=escalated-migrations` then `php artisan migrate`.
- The connect and browser extensions pages need `@escalated-dev/escalated` 0.12.13.
- The API stays off by default. Set `ESCALATED_API_ENABLED=true` to serve it and the extension pages.

## [1.9.20] - 2026-11-26
### Security
- **Mobile token refresh:** `POST {mobile_prefix}/auth/refresh` now issues a replacement that keeps the original token's name and abilities and never expires later than the original. Its expiry is the earlier of the original expiry and `escalated.api.token_expiry_days`; a token without an expiry gets the configured lifetime, or none when that is unset. Before, a refreshed token took a fresh `token_expiry_days` expiry (none by default), so refreshing could outlast the expiry an admin set. Customer sessions refreshed by the mobile app now end when the original login's expiry is reached, and the app signs in again.

## [1.9.19] - 2026-11-26

### Upgrading
- **Inbound email settings:** with `ESCALATED_INBOUND_EMAIL` on, choosing IMAP (or another provider) on the Settings page now decides whether `escalated:poll-imap` is scheduled, and switching inbound email off there stops it. With `ESCALATED_INBOUND_EMAIL` off the Settings page shows a note instead of the inbound controls, which had no effect. The unused SES region field is gone.
- **`ctx.agents.all` returns staff only** (agents and admins by the staff gates or `agent_scope`), as `{id, name, email}`. It used to return every user.

### Added
- **Signed-in visitors on the widget (#319):** `escalated.widget.trust_signed_in_visitors` (`ESCALATED_WIDGET_TRUST_SIGNED_IN`, default false). When on, a visitor signed in to your app who uses the widget on the same origin opens tickets and chats without an emailed code, under their own account's name and email, and their widget tickets and chats are linked to the account so they show in their ticket list. Embedding sites, visitors who are not signed in and unverified `MustVerifyEmail` users still get the code. See docs/guest-access.md.
- `Escalated::userDisplayName($user)` and `Support\StaffDirectory` for listing staff without assuming a `name` column.

### Fixed
- The widget's ticket status lookup tells the requester's own replies from the agent's by identity (it marked every reply with an author as the agent's), as live chat does since #317.
- **Hosts without a `name`, `is_agent` or `is_admin` column (#316):** a staff reply containing an email address no longer fails (the `@` inside an address is not a mention, and mentions use the display column's email fallback). The audit log, the skill form, mention suggestions and `ctx.agents.all` no longer query `users.name`. The skill form lists and accepts only staff by the gates when there are no role columns. The admin Users page no longer orders by or writes missing role columns: it shows access from the gates with read-only switches.
- **Inbound email (#322):** the SES adapter reads the support address from Settings. docs/inbound-email.md and the config comment say what the config switch and each setting decide, and that every webhook adapter is accepted, each checked against its own credential.
- **Real-time docs (#318):** the broadcasting config comment said the frontend falls back to polling. It does not, except the agent ticket list from frontend 0.12.12. The comment and docs/agent-panel.md now say that `escalated.broadcasting.enabled` gates both the events and the channel authorisation, that live chat needs it plus Laravel Echo (`window.Echo` or the plugin's `echo` option), and what updates without it.
- **Tailwind setup (#261):** `escalated:install` and docs/frontend-integration.md now scan the package's `.js` files too (`src/**/*.{vue,js}` for v3, `@source '../../node_modules/@escalated-dev/escalated/src'` for v4), where some badge colours are defined.

## [1.9.18] - 2026-11-25

### Upgrading
- **The Slack inbound route is registered only while `escalated.slack.enabled` is on.** Installs using Slack already have it on; others lose an unused unauthenticated route. The flag can now also come from `ESCALATED_SLACK_ENABLED`.
- **Recurring jobs:** `escalated.scheduling.auto_register` now reads `ESCALATED_SCHEDULE_AUTO_REGISTER` (default false, unchanged). A `config/escalated.php` published earlier keeps its own value. Admins now see a warning on Settings and Reports when `escalated:check-sla` has not run for 15 minutes; if you schedule the commands, nothing to do.

### Added
- **Agents can run live chats (#320).** New agent routes `escalated.agent.chat.active`, `.queue`, `.accept`, `.end`, `.transfer`, `.message` and `.typing` under `/{prefix}/agent/chat`. Any agent who can see the ticket may accept a waiting chat; the chat's own agent and admins may end, transfer, send and type. The admin `escalated.admin.chat.*` routes are unchanged. See docs/agent-panel.md#live-chat.
- Agents get `escalated.chat_enabled`, `escalated.active_chats` (their own active chats) and `escalated.chat_queue` (waiting chats) as shared props while live chat is on, for the agent panel's live chats panel. The agent ticket list takes `live_chat=1`.
- The chat message routes take `is_internal_note: true`, which adds an internal note to the ticket instead of sending the visitor a message.
- **Staff-only installs:** `escalated.routes.customer_middleware` (default `[]`) adds middleware to the customer portal and customer KB routes, e.g. `['can:escalated-agent']`. See docs/configuration.md#staff-only-installs.
- `escalated.widget.enabled` (`ESCALATED_WIDGET_ENABLED`), `escalated.guest.routes_enabled` (`ESCALATED_GUEST_ROUTES`) and `escalated.mobile_api.enabled` (`ESCALATED_MOBILE_API`), all default true: false registers no widget, guest portal or customer mobile API route. The runtime `widget_enabled` and `guest_tickets_enabled` settings work as before.
- `escalated:check-sla` records a heartbeat; the `scheduler` prop on Admin Settings, Reports and Reports/Dashboard (`healthy`, `last_run_at`, `message`, `commands`) drives the warning.
- `escalated:install` turns on schedule auto-registration for new installs, prints the cron entry, and runs a setup check for undefined staff gates and a user model without `Ticketable`.

### Fixed
- **Live chat can be turned on from the admin Settings page (#321).** `chat_enabled` is now one of the settings it shows and saves, so **Settings > Live Chat > Enable Live Chat** appears.
- **Live chat tells agents and customers apart by identity, not account type (#317).** When staff and customers are the same user model, the agent's chat transcript and the widget no longer show the customer's lines as the agent's, or the agent's as the customer's. On a ticket with a requester (`guest_policy_mode = guest_user`), the visitor's messages are written as the requester's, so they no longer count as the first response or notify the requester about their own message.
- The chat typing event names the staff member who is typing, rather than the chat's assigned agent.
- **The agent and admin ticket pages now include `ticket.subjects`**, serialised as the API ticket resource does, so the sidebar's Related card shows linked host records. Ticket actions still see the links as models. A link whose model class no longer exists renders as missing on these pages and in the API instead of failing the request.
- **A host user model without `Ticketable` no longer hits a raw TypeError on staff actions.** The staff middleware throws `UserNotTicketableException`, naming the model, the contract and how to add it. This includes the embedded admin with `replace_admin_gate` on, where `EnsureTicketableActor` takes the admin gate's place.
- **The SDK plugin bridge no longer starts Node on every request (#314).** If `@escalated-dev/plugin-runtime` isn't installed, nothing is spawned and one info line is logged per day, where before every request and artisan command logged "failed to start plugin runtime" at error level. After the first start, plugin routes are registered from cached manifests, and the runtime starts on the first hook that needs it. Restart backoff is now kept in the cache, so it holds across PHP-FPM requests. No host changes needed; `ESCALATED_PLUGINS_SDK_ENABLED=false` is no longer required as a workaround.
- `docs/plugin-sdk.md` showed an outdated default `runtime_command` path.

## [1.9.17] - 2026-11-07

### Upgrading
- No host changes: the package's code and `composer.json` are unchanged. Everything below is in the Docker demo host app, which is not shipped.

### Changed
- **Docker demo host app (not shipped):** @escalated-dev/escalated ^0.12.9, @inertiajs/vue3 ^3.11.0, tailwindcss and @tailwindcss/postcss ^4.3.5, laravel-vite-plugin ^3.2.1, vite 8.3.6, postcss 8.5.32, vue 3.5.45 and axios 1.21.0 (#299, #300, #301, #306).
- Dependabot no longer runs for the demo host app's Composer file, which it cannot resolve outside the Docker image, and holds the deferred `pestphp/pest` 5, `pestphp/pest-plugin-laravel` 5 and `symfony/dom-crawler` 8 majors (#301, #302).

## [1.9.16] - 2026-11-05

### Upgrading
- **Optional: embed the admin in your own admin panel.** Off by default; with no `escalated.ui.embed` configuration every route, page, shared prop, header and gate is unchanged (a test compares the whole route table with the one before this change). A published `config/escalated.php` without the new `ui.embed` block keeps it off. See docs/embedding-admin.md.
- **New migration:** `escalated_tickets.last_customer_activity_at` and the `escalated_ticket_reads` table. Run `php artisan migrate`. Existing tickets get no activity, so none of them turn unread on upgrade.
- **New migration:** the `escalated_customer_presence` table. Run `php artisan migrate`.
- **@mention notifications come only from staff.** A mention in a customer, guest or contact reply no longer creates a mention or notifies anyone; mentions in agents' and admins' replies and internal notes work as before. Hosts calling `MentionService::processMentions()` for customer-authored replies get no mentions.
- **Assigning a ticket to yourself no longer sends you an assignment notification** (email or in-app).
- **Staff get an in-app `ticket_reply` notification only for customer-side replies.** Another agent's reply on your ticket still emails you as before, but it no longer goes into the `notifications` table.

### Added
- **Embedding the admin in your own admin panel** (optional; ADR 2026-11-05-embeddable-admin). `Escalated::embedAdmin(prefix:, middleware:, layout:, rootView:, mode:, replaceAdminGate:, frameAncestors:)`, or the `escalated.ui.embed` config keys (`ESCALATED_EMBED`, `ESCALATED_EMBED_MODE`, `ESCALATED_EMBED_PREFIX`, `ESCALATED_EMBED_FRAME_ANCESTORS`):
  - the `escalated.admin.*` routes (admin screens, plugin admin, API tokens) and SDK plugin admin pages move under the host's prefix and middleware with the same route names; Escalated's admin gate stays unless `replace_admin_gate` is set; agent, customer, guest, widget, API, SSO, two-factor and newsletter routes do not move;
  - embedded pages share `escalated.embed` (`enabled`, `mode`, `layout`, `route`, `base_url`, `allowed_origins`); every page shares `escalated.navigation`, the admin menu filtered by the admin gate, feature switches and route permissions, with plugin admin items; `Escalated::adminNavigation()` returns the same for Blade;
  - `root_view` renders embedded pages in the host's Blade layout;
  - iframe mode sends `Content-Security-Policy: frame-ancestors 'self' <origins>` and drops `X-Frame-Options` on embedded responses only.
- **Agents set their own status** through `PUT`/`POST /{prefix}/agent/status` (`escalated.agent.status`, body `{ status: online | away | offline }`), light agents included. It is stored in the agent profile's `chat_status`, the field live-chat routing reads; the admin route `escalated.admin.chat.status` stays as an alias and now also answers `agent_status`. Agents get the shared `escalated.agent_status` (`offline` until set) and `escalated.agent_statuses`. See `docs/agent-panel.md`.
- **Knowledge-base search for agents:** `GET /{prefix}/agent/kb/search?q=` (`escalated.agent.kb.search`, `kb.view` under roles & permissions) answers `{ data: [{ id, title, excerpt, url, category, updated_at }] }` for published articles, title matches first. 404 while the knowledge base is off. See `docs/agent-panel.md`.
- **Per-agent unread tracking.** Ticket list rows and the ticket page carry `is_unread`, and `inbox.unread` counts unread open tickets per queue. A ticket is unread when it has customer activity (creation, or a public reply or chat message from the customer side) newer than the agent's last visit. Opening it in the agent panel marks it read; `escalated.agent.tickets.read` / `.unread` and the bulk actions `mark_read` / `mark_unread` set it by hand. See `docs/agent-panel.md`.
- **Customer online status on agent pages:** `requester_online` and `requester_last_seen_at` on ticket list rows and the agent ticket page. Last-seen comes from customer-portal requests, widget live chat and the widget's ticket status lookup, written at most once per customer every 30 seconds. "Online" means seen within `escalated.presence.online_window_seconds` (env `ESCALATED_PRESENCE_ONLINE_WINDOW`, default 120). Customers never see it. See `docs/agent-panel.md`.
- **Agent notifications feed:** `GET /{prefix}/agent/notifications` (`escalated.agent.notifications.index`), `POST .../{id}/read` and `POST .../read-all`, over the existing database notifications, plus the shared `escalated.notifications.unread_count` for agents. Items are `{ id, type, title, body, ticket, url, created_at, read_at }`; tickets the agent can no longer view are redacted. New in-app-only notifications for SLA warnings (to the assignee) and chat transfers (to the receiving agent). Each new item is broadcast as `notification.created` on `escalated.agents.{id}` while broadcasting is on. Titles are translated in all 14 locales. See `docs/agent-panel.md`.

### Security
- **Only staff-authored content triggers @mention notifications.** A customer reply that named an agent (`@Name` or `@{Full Name}`) created a mention and notified that agent, so customers could ping any agent directly. Mentions now come only from replies and internal notes written by an agent or admin (the `escalated-agent` / `escalated-admin` gates, and a staff seat in tenant mode); customer, guest and contact replies never create a mention or a notification. This matches the other Escalated backends and ADR 2026-11-05-agent-panel-data.

### Changed
- **`MentionService::processMentions()` ignores replies whose author is not staff.** Hosts calling it directly for customer-authored replies get no mentions. `MentionService::authoredByStaff()` exposes the check.

### Fixed
- **Article search takes `%` and `_` literally.** The customer knowledge base and widget article search passed them through to `LIKE`, so a search for `%` matched every article. It also ignores case on PostgreSQL now, as it already did on MySQL and SQLite.

## [1.9.15] - 2026-11-04

### Upgrading
- **The agent ticket pages send the agent panel's optional `inbox` and `queue` props** (shared frontend `docs/agent-panel.md`). Each list request runs a few extra count queries (3 counts, 5 built-in views, 4 stats and one per saved view, up to 50 views), cached per agent and queue for `escalated.agent_inbox.cache_seconds` (env `ESCALATED_AGENT_INBOX_CACHE_SECONDS`, default 10; 0 turns the cache off), so counts can lag a change by that long. Older frontends ignore the props.
- **A ticket's `latest_reply` is now its latest public reply.** It used to be `null` whenever the newest reply was an internal note, so the list showed no preview, `last_reply_at` and `last_reply_author` were empty, and the agent dashboard's recent tickets did the same. Internal notes are still never used.

### Added
- **`inbox` on `Escalated/Agent/TicketIndex` and `Escalated/Agent/TicketShow`** (not in cloud mode, where tickets are not stored locally): `{ counts: { mine, unassigned, all }, views: [{ id, name, count, filters }], stats: { open, urgent, sla_at_risk, resolved_today } }`. Every number is a count through the ticket list's own filters and the ticket visibility scope (department visibility, account scoping), so it is what the agent sees by opening that list.
  - `counts` and view counts are of unresolved (not resolved or closed), unsnoozed tickets, unless a view's filters name a status.
  - `views` are the built-in views `urgent` (`priority=urgent&open=1`), `sla_at_risk` (`sla_at_risk=1`), `waiting_on_me` (assigned to the agent, `status=waiting_on_agent`), `waiting_on_customer` (assigned to the agent, `status=waiting_on_customer`) and `recently_updated` (`open=1&updated_within_hours=24&sort_by=updated_at`), then the agent's own and shared saved views (`SavedView`), by position.
  - `stats` are for the current queue: the queue's filters plus `status=open`; `priority=urgent` (unresolved); `sla_at_risk=1`; `status=resolved&resolved_today=1`.
- **`queue` on both pages:** `{ key, title }`, with `key` `mine` (`assigned_to=<agent>`, or `assigned=me` / `assigned_to=me`), `unassigned` (`unassigned=1`), `all`, or `view:<id>` for a view picked with `view=<id>` or by sending exactly its filters. An unknown view id, or another agent's private view, selects nothing. The ticket page gets the queue last opened in the list (kept in the session), or `all`.
- New ticket list filters: `sla_at_risk=1` (unresolved, with an SLA breached or a first response still unsent or resolution due within 60 minutes), `resolved_today=1` (resolved since the start of today), `open=1` (not resolved or closed) and `updated_within_hours=<1..8760>`. They are validated, and apply to every caller of the local driver's ticket list.
- Translations for the queue and built-in view names (`escalated::messages.agent_inbox.*`) in all 14 locales.
- **`agents` on `Escalated/Agent/TicketShow`:** `[{ id, name }]`, the agents and admins the ticket can be assigned to (the staff gates, the host's `escalated.authorization.agent_scope` when set, and department visibility / account scoping), so the agent panel can reassign a ticket and not only take it. The shared frontend declares the prop; a frontend that does not ignores it.
- **`requester_tickets` on the agent ticket page's `ticket`:** the requester's five most recent other tickets (`id`, `reference`, `subject`, `status`, `created_at`, `updated_at`), matched as `requester_ticket_count` is (the requester, or a guest's email) and through the ticket visibility scope. The agent panel's customer panel lists them as previous conversations. `related_tickets` is unchanged and still means linked tickets.
- **Agents can snooze and unsnooze from the agent panel:** `POST {prefix}/agent/tickets/{ticket}/snooze` (`snoozed_until`, a future date) and `POST {prefix}/agent/tickets/{ticket}/unsnooze`, named `escalated.agent.tickets.snooze` and `escalated.agent.tickets.unsnooze`, authorized as a ticket update. Until now only the admin panel had snooze routes. Both need the `ticket.edit` permission when roles and permissions are on, as the admin routes do.

### Not sent
- `is_unread` and `requester_online`: Escalated tracks no per-agent read state or customer presence, so the list rows carry neither. Live chat tickets are still marked through `is_live_chat`.

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.8. The widget's source did not change in 0.12.8; the bundle is rebuilt with Vue 3.5.44, so it behaves as before.

## [1.9.14] - 2026-10-30

### Upgrading
- **An Inertia visit to an Escalated route that ends in 403, 404, 419, 429, 500 or 503 now gets the shared `Escalated/Error` page** (props `status` and a translated `message`, as Rails sends them) instead of the host's HTML error page, which the Inertia client could only show in a modal. Full page loads, JSON and API requests, and the host's own routes are untouched, and so are validation, authentication and redirect responses. The message is generic per status (`escalated::messages.errors.*`, publishable); an exception's own message never reaches the page. While `app.debug` is on, a 500 is left to the framework's debug page. It is a render callback on the host's exception handler, registered only while the built-in UI is enabled.

## [1.9.13] - 2026-10-30

### Upgrading
- **Plugin `ctx.tickets.create`, `ctx.tickets.update` and `ctx.replies.create` now go through the ticket service** (plugin contract, The plugin context), so a plugin's ticket or reply behaves like one written over the API. A new ticket gets the default priority and type, the opening activity and the default SLA; a `status` on create or update is a status change (`ticket.status_changed`, the activity log, and the configured transitions: a change they do not allow is an error and writes nothing); a priority or department change is logged and announced (`ticket.priority_changed`, `ticket.department_changed`); a reply or note is logged, its @mentions processed, and authored by the signed-in user of the request the plugin is serving, or by nobody. An unknown `ticket_type` is now an error. While a plugin action is being delivered, the same action raised by a plugin's own write is not delivered to plugins again (nesting stops at three), so a `ticket.created` handler that opens a ticket no longer triggers itself; webhooks and workflows still see every event. `Ticket::addReply()` accepts a null author.

## [1.9.12] - 2026-10-30

### Upgrading
- **`ctx.replies.create`, `ctx.tickets.create`, `ctx.tickets.update` and `ctx.tags.create` only accept the plugin contract's fields** (plugin contract, The plugin context). Any other key is an error naming it, instead of being mass-assigned (replies, tags) or silently dropped (tickets). Replies: `ticket_id` (an existing ticket), `body`, `is_internal` (true makes a note); the author is the signed-in user of the request the plugin is serving, or nobody, and a plugin can no longer set `author_*`, `is_internal_note`, `type`, `is_pinned` or `metadata`. Tickets: `subject`/`title`, `body`/`description`, `priority`, `status`, `department_id`, `ticket_type`, `metadata`, and on create `channel` (default `api`) and `contact_id` or `requester_email`/`requester_name` (a contact, found or created); never a requester id, assignee, reference or SLA field. An unknown priority, status, channel, department or contact is an error. Tags: `name`, `slug`, `color`. Plugins that sent other keys must drop them. `ctx.tickets.create` works again: it wrote a `body` column that does not exist and never set the required description. Tickets get a new channel value, `api`.
- **SDK plugin pages, endpoints and webhooks are now mounted on the plugin's slug** (plugin contract, Identity), not its raw name: `@acme/plugin-crm` answers at `{prefix}/admin/plugins/acme--plugin-crm/...`, `{prefix}/api/plugins/acme--plugin-crm/...` and `{prefix}/webhooks/plugins/acme--plugin-crm/...`, and its routes are named `escalated.plugin.acme--plugin-crm.*` (page route names replace `/` in the page route with `--`). The old `/plugins/@acme/plugin-crm/...` URLs are 404. Update any webhook URL registered with a third party for a scoped plugin; plugins without `@` or `/` in their name keep their URLs. Menu items point at the new page URLs. Two installed plugins whose names give the same slug are a configuration error: neither is mounted, and the error names both.
- **`ctx.*` calls from the plugin runtime act for the plugin the host sent the call to, not for the `plugin` the runtime names** (plugin contract, The plugin context). During an endpoint, webhook, cron, badge, activate or deactivate call, every `ctx` call acts for that call's plugin. During an action or filter, a `ctx` call must name one of the active plugins the hook was sent to, or it is refused; a `ctx` call outside any host call is refused too. `ctx.log` is never refused.
- **SDK plugins can now be activated and deactivated, and only active ones run** (plugin contract, Lifecycle). Before, every SDK plugin the runtime loaded got every hook, cron schedule and badge, and its routes and menus were live, with no way to switch it off. The first time the runtime starts after upgrading, every SDK plugin installed at that moment is recorded active in `escalated_plugins`, so nothing that ran before stops. SDK plugins installed afterwards start inactive: activate them on **Admin > Plugins**. No migration is needed. Inactive SDK plugins get no hooks, cron or badges, add no menus, widgets or slots, answer 404 on their pages, endpoints and webhooks, and have their `ctx` calls refused (except `ctx.log`). The runtime still loads every installed plugin; `@escalated-dev/plugin-runtime` versions that honour the `plugins` list the host sends with `action` and `filter` run only active plugins' handlers, and with older ones an inactive plugin's handler can still run but cannot read or write through `ctx`.
- Activating or deactivating a plugin from **Admin > Plugins** now answers with a 303 to the index instead of a redirect back, and an unknown slug is an `error` flash (404 for JSON requests) instead of creating an `escalated_plugins` row. The page receives `can_upload: true`.
- **SDK plugin cron schedules now run.** Run `php artisan escalated:plugins:cron` every minute (`Schedule::command('escalated:plugins:cron')->everyMinute()`), or turn on `escalated.scheduling.auto_register`, which now schedules it unless plugins, SDK plugins or tenant mode say otherwise. Until you do, schedules still never run.
- **Roles & permissions is now an install-level switch, off by default** (`escalated.access.roles_permissions`, env `ESCALATED_ROLES_PERMISSIONS`; ADR 2026-10-29-configurable-access-features). Roles were stored but never enforced, so off is how every install already behaved, with two visible differences:
  - While it is off, the roles screens (`{prefix}/admin/roles*`) answer 404.
  - While it is off, the newsletter screens no longer check `newsletters.manage` / `newsletters.send`; the admin gate decides, like every other screen. Installs that used those permissions to restrict admins must turn the switch on.
  To enforce roles: seed the permissions (`php artisan db:seed --class="Escalated\Laravel\Database\Seeders\PermissionSeeder"`), give every staff user a role (`php artisan escalated:roles:assign you@example.com admin`), then set `ESCALATED_ROLES_PERMISSIONS=true`. Passing the admin gate grants no permissions by itself, so an admin without a role is refused everywhere but their own two-factor screen. See `docs/access-control.md`.
- **Two-factor authentication is now an install-level switch, off by default** (`escalated.access.two_factor`, env `ESCALATED_TWO_FACTOR`). Enrolment was possible but no login was ever challenged. While it is off, the two-factor screen and its setup/confirm/disable routes answer 404 (they answered 200 before) and nobody is challenged; enrolments are kept. To enforce it, run `php artisan migrate` (adds the nullable `last_used_step` column to `two_factor`), then set `ESCALATED_TWO_FACTOR=true`; users who already enrolled are challenged from their next visit. See `docs/access-control.md`.
- **Single sign-on is now an install-level switch, off by default** (`escalated.access.sso`, env `ESCALATED_SSO`). SSO settings were saved but nothing signed anyone in. While it is off, the SSO settings screen (`escalated.admin.settings.sso*`) answers 404 (it answered 200 before) and so does every sign-in route; stored settings are kept. To use it, run `php artisan migrate` (creates `escalated_sso_message_ids`), set `ESCALATED_SSO=true`, give the IdP the endpoints from the SSO settings page, and decide on `escalated.sso.create_users` / `sync_roles` (both default off). See `docs/access-control.md`.
- `SsoService::validateSamlAssertion()` is replaced by `validateSamlResponse()`, and `validateJwtToken()` now requires `exp`, `aud` and a single-use `jti` and returns `{email, name, role}` without `claims`. Neither was called anywhere in the package; hosts that called them directly must update.
- The two-factor screen (`escalated.admin.two-factor.*`, same URLs) is now open to every staff user, not only admins, since it manages the signed-in user's own account.
- The shared `escalated.permissions` prop is `['*']` for staff while the switch is off (it was the user's role slugs, which nothing enforced), and `escalated.features.roles_permissions` tells the frontend whether roles are on.
- **Plugin UI extensions are shared as `escalated.plugins`** (`menuItems`, `pageComponents`, `dashboardWidgets`), the shape the shared frontend reads. The old `plugin_menu_items`, `plugin_dashboard_widgets` and `plugin_pages` shared props are gone; the bundled pages never read them. Admin menu items go to admins only, and items with a `permission` (or an SDK `capability`) the viewer lacks are left out. With nothing to show, `escalated.plugins` is `{}`.
- **Plugins now receive the canonical domain events.** `ticket.created`, `reply.created`, `note.created`, `ticket.status_changed` and the rest of the event vocabulary are delivered after commit to native plugins' `escalated_add_action()` callbacks and to SDK plugins' `actions`, with the payload in `docs/plugins.md`. The documented `escalated_ticket_created` hook was never fired; listen for `ticket.created` instead. A throwing plugin action is logged and no longer reaches the request.
- **`ctx.tickets.query` and `ctx.replies.query` only accept the plugin contract's filter keys.** Tickets: `id`, `reference`, `status`, `priority`, `channel`, `ticket_type`, `department_id`, `requester_id`, `contact_id`, `assigned_to`. Replies: `ticket_id`, `is_internal` (the internal-note flag), `type`. Any other key, or a non-scalar value, is an error instead of a column name. Results are capped at 500 rows.

### Added
- **SDK plugins on Admin > Plugins** (plugin contract): listed by slug with `name`, `version`, `description`, `is_active`, `activated_at`, `source: composer` and `provides` counts; activate sends the runtime `activate {plugin}`, deactivate sends `deactivate {plugin}` (`PluginBridge::activate()` / `deactivate()`); uninstall is refused (npm manages them).
- **Lifecycle actions `plugin.activated`, `plugin.deactivated` and `plugin.uninstalling`** with `{plugin, slug}`, to native and SDK plugins, in the contract's order. A throwing callback is logged and does not undo the transition.
- **Widget badges** (plugin contract, Badges): an SDK plugin widget with a badge function (`hasBadge: true`) carries `badge` in `escalated.plugins.dashboardWidgets`, asked from the runtime as `badge {plugin, component}` as the viewer, within 5 s (`null` when it fails). A native widget registered with `'badge' => fn ($user) => ...` (or a number or string) gets the same. Widgets without one carry no `badge` key. `PluginBridge::badge()`.
- **SDK plugin cron** (plugin contract, Cron): `escalated:plugins:cron` sends `cron {plugin, schedule}` to the plugin runtime for every schedule in a plugin's `cronSchedules` that is due that minute (five-field expressions, UTC, via `dragonmantank/cron-expression`), as no user, within 30 s. An unreadable expression is logged and skipped, a failing schedule is logged and never stops the others, and nothing runs in tenant mode or with plugins off. `--at=<time>` runs a given minute. Only active plugins' schedules run.
- **Roles & permissions are enforced when switched on.** Every admin, agent and staff API route needs its permission from the user's roles as well as the host gate (`EnforceRoutePermissions`, map in `src/Support/RoutePermissions.php`; unmapped routes are refused, and a test checks every route is mapped). Status changes to `resolved`/`closed`/`reopened` also need `ticket.close`, bulk actions need each action's permission, and the staff API checks the token owner's permissions. Failing answers 403.
- `php artisan escalated:roles:assign {user} {role=admin}` gives a user a role by email or ID.
- **Two-factor is enforced when switched on.** A staff user with a confirmed enrolment must pass `Auth/TwoFactorChallenge` (`GET|POST {prefix}/two-factor/challenge`, throttled to 5 a minute) with a TOTP or single-use recovery code before any admin or agent route, once per login. A TOTP code cannot be used twice. `escalated.two_factor.required` (`ESCALATED_TWO_FACTOR_REQUIRED`) or the `two_factor_required` setting makes every staff user enrol first. `php artisan escalated:two-factor:reset {user}` clears an enrolment. The page props are `action` and `error`; shared props gain `features.two_factor` and `two_factor_required`, and `Admin/Settings/TwoFactor` gains `required`.

- **Single sign-on works when switched on.** `GET {prefix}/sso/login` starts sign-in with the provider chosen in the admin. SAML (`onelogin/php-saml`, strict) requires a signed assertion from the configured certificate and checks Issuer, Audience, Destination, Recipient, validity windows, InResponseTo against requests this install issued (single use) and assertion replay. OAuth 2 / OIDC (`league/oauth2-client`) uses a session-bound `state` and PKCE S256 and reads the userinfo endpoint. JWT (`firebase/php-jwt`) pins the configured algorithm and requires `exp`, `aud` and a single-use `jti`. Users are matched by email; `escalated.sso.create_users` creates unknown ones and `escalated.sso.sync_roles` maps the role attribute to an Escalated role. New routes `escalated.sso.login`, `.saml.metadata`, `.saml.acs`, `.oauth.callback`, `.jwt.callback`; the SSO settings page gains an `endpoints` prop; shared `features.sso`.

### Security
- The old SAML check verified the signature over `SignedInfo` without checking the reference digests, so the signed content was not bound to the assertion, and it checked no Audience, Destination, InResponseTo or replay. It is replaced by `onelogin/php-saml` as above.
- Plugin ticket and reply queries used the filter's keys as column names, so an SDK plugin could filter on any column (such as `guest_token`) or pass an arbitrary column expression. Keys are now mapped through a whitelist.
- `ctx.emit` drops hook names that would impersonate a canonical event, a legacy alias of one, or a plugin lifecycle action.

### Changed
- `POST {prefix}/admin/settings` (`escalated.admin.settings.update`) now accepts a partial payload: every key is optional, a key that is sent is validated as before, and keys left out keep their stored value. The shared `Admin/Settings/TwoFactor` page uses this to save `two_factor_required` on its own. The full Settings page still sends every key, so nothing changes for it.
- TOTP uses `pragmarx/google2fa` (new dependency) instead of hand-written code, and new secrets are 32 base32 characters (160 bits) instead of 16. Existing secrets keep working.
- `PUT {prefix}/admin/users/{user}/roles` (`escalated.admin.users.roles`, needs `role.manage`) replaces a user's roles; you cannot remove your own `role.manage`. While roles are on, the users page also receives each user's `roles` and the assignable `roles`.

## [1.9.11] - 2026-10-28

### Upgrading
- **Disabled guest, widget and chat routes answer 404.** These features are switched by admin settings stored in the database, so their routes stay registered (route caching cannot read settings) and now answer 404 while the feature is off, through the new `EnsureFeatureEnabled` middleware:
  - `guest_tickets_enabled` (default on): every `{prefix}/guest/*` route, including viewing, replying to and rating an existing guest ticket by its link, and widget ticket creation, verification and lookup for tickets. Before, viewing, replying and rating kept working with guest tickets off, and widget ticket creation, verification and lookup answered 403.
  - `widget_enabled` (default off): widget `/config`, `/articles`, `/articles/{slug}`, `/tickets` and `/tickets/{reference}`, which answered 403 before. The bundled widget already treats a failed `/config` as "no settings".
  - `chat_enabled` (default off): the visitor chat routes (`/chat/start`, `/chat/{session}/message(s)`, `/typing`, `/end`, `/rate`) and chat verification. Before, start and verification answered 403 and the others still served an existing chat. `/chat/availability` still answers `{"available": false, "message": "Chat is disabled."}` so the widget can hide its chat tab. The agent chat screens and chat settings stay available so admins can turn chat on and agents can wrap up.
  Hosts that expected 403 from these routes should treat 404 the same way. Nothing changes while the features are on, and guest tickets stay on by default.
- **The cloud webhook receiver is registered only when `escalated.hosted.signing_secret` (`ESCALATED_CLOUD_SIGNING_SECRET`) is set.** Without it, `POST /escalated/cloud/webhook` now answers 404 instead of 503. Synced installs that already set the secret are unaffected; if you cache routes, run `php artisan route:cache` again after setting it.

### Security
- **`escalated:tenant-retry` again refuses a failed job whose tenant does not own its models.** Laravel 13's `queue:retry` now catches `ModelNotFoundException` while it reads the job's retry deadline and re-queues the job anyway, so a payload tagged with one tenant but carrying another tenant's models went back on the queue instead of staying failed. The command now restores the job's models under the job's own tenant before re-queuing it; a mismatch fails that ID and leaves it in the failed-jobs table, as before.

## [1.9.10] - 2026-10-22

### Upgrading
- Import adapters should send each attachment's bytes as `content` (a string of the file's bytes); the importer stores them on the attachment disk like any upload, subject to `escalated.tickets.max_attachment_size_kb`. An attachment record that sends only a `path` is now accepted only when that path is a plain relative path inside `escalated.attachments.import_path` (default `escalated/imports`, env `ESCALATED_IMPORT_ATTACHMENTS_PATH`) on the import disk and the file exists; any other path fails that record and is logged on the import job. Adapters that wrote files elsewhere on the disk should move them under that directory or send `content`.

### Security
- **Import adapters can no longer point attachments at arbitrary files.** The importer saved whatever `path` an adapter returned as the attachment's path on the import disk, so a misbehaving or compromised adapter could make an imported attachment serve any file on that disk (the host's own files, or another ticket's private attachment) to whoever can download it. Paths are now confined to the import directory: absolute and drive paths, stream wrappers, backslashes, NUL bytes, `.`/`..` segments and look-alike prefixes are rejected.

### Fixed
- Imported tickets failed to save: the importer wrote the adapter's `title` to a `title` column the tickets table does not have. It now writes `subject` (from `subject`, else `title`) and `description`.
- Imported attachments failed to save because `original_filename` was never set. It now records the adapter's `filename`.

## [1.9.9] - 2026-10-22

### Fixed
- **The agent detail report shows the agent.** `GET admin/reports/agent/{id}/detail` (`Escalated/Admin/Reports/AgentDetail`) sent `agent_id`, `metrics` and `percentiles`, none of which the shared screen reads, so it rendered "Unknown Agent" and zeroes. It now sends what the screen declares: `period_days`, `agent {id, name, email}`, `total_tickets`, `resolved_tickets`, `avg_frt`, `avg_resolution`, `csat_score` (null without ratings), `response_percentiles {p50..p99}`, `productivity` (per day, `{label, value, values: [replies, resolved]}`), `workload` (tickets created per day), `csat_breakdown` (`N stars` counts), and `prev_*` for the same number of days before. Nothing else read the old keys. New `ReportingService::agentDetail()` computes them.

## [1.9.8] - 2026-10-22

### Upgrading
- Run `php artisan migrate`. The new migration adds a nullable `business_schedule_id` (foreign key to `business_schedules`, `ON DELETE SET NULL`) to `sla_policies` and `departments`, honouring the table prefix and `escalated.connection`. Until an admin creates a business schedule, business-hours deadlines are counted exactly as before, against `escalated.sla.business_hours`.
- Saving a webhook with the secret field left blank now keeps the stored secret, because the form no longer receives it. Send `clear_secret: true` to remove it.
- The SSO settings form posts the mask (`********`) back for a secret the admin did not change, and it is ignored; any other value replaces the stored secret, as before. The general settings page's older `abc*****` mask is still recognised.

### Added
- **Business schedules count SLA deadlines.** For a `business_hours_only` policy, `SlaService` counts in the policy's business schedule, else the ticket department's, else the default schedule, and only falls back to `escalated.sla.business_hours` when none applies. This applies when a policy is attached and when a department change selects it again. `BusinessHoursCalculator` now honours the schedule's time zone and holidays (one-off and recurring), counts real elapsed time across daylight-saving changes, and supports overnight windows and `24:00`; a schedule with no open day counts calendar time. See `docs/sla-policies.md#business-hours`.
- SLA policy and department saves accept `business_schedule_id` (nullable, must exist; tenant-checked). It changes only when sent, so forms that do not send it leave it as it is. Deleting a business schedule clears it from policies and departments. The SLA policy and department form pages receive a `schedules` prop (`[{id, name}]`, by name) for the shared frontend's **Business hours schedule** picker.

### Security
- **Stored secrets are no longer sent to admin pages.** The import pages received each import job with its decrypted source-platform credentials (`ImportJob` did not hide `credentials`), and the webhook index, edit and delivery-log pages received each webhook's signing secret. `ImportJob` now hides `credentials` and the import index and progress pages are built from an explicit field list (`ImportJob::toPageProps()`); the import run still reads the credentials server-side. `Webhook` hides `secret` and exposes `has_secret` instead. The SSO settings page now shows `sso_jwt_secret` and `sso_oauth_client_secret` as a mask instead of their values, and the general settings page masks the Mailgun signing key, Postmark inbound token and IMAP password completely (it showed their first three characters). `TwoFactor` (`secret`, `recovery_codes`) and `ApiToken` (`token` hash) hide their secrets too, though no page sent them.

### Fixed
- A business-hours deadline counted against `escalated.sla.business_hours` whose `timezone` differs from the app time zone was stored as that zone's wall-clock time, so it was off by the difference between the two zones. It is now stored at the right instant. Installs whose configured zone matches the app zone (the defaults are both UTC) are unaffected.

## [1.9.7] - 2026-10-21

### Upgrading
- Run `php artisan migrate`. The new migration rewrites stored workflow `trigger_event` values from legacy names (`ticket.replied`, `internal_note.added`, `tag.added`, `chat.session_started`, ...) to their canonical names (ADR 2026-10-21-event-vocabulary). Workflows saved under a legacy name keep firing without it.
- The endpoint in `escalated.notifications.webhook_url` receives every event, so it now also receives `chat.started`, `chat.assigned`, `chat.transferred`, `chat.message` and `chat.ended`. Admin webhooks receive them only once subscribed.
- The workflow builder offers `reply.created` instead of `ticket.replied`.
- Required department is opt-in (`escalated.tickets.require_department`, default `false`); existing installs are unaffected.

### Added
- **Required department.** New `escalated.tickets.require_department` (default `false`, env `ESCALATED_REQUIRE_DEPARTMENT`) and `escalated.tickets.default_department_id` (env `ESCALATED_DEFAULT_DEPARTMENT_ID`). When required, a ticket created without a department gets the default; with no default (or a default that no longer exists) creation fails with a `department_id` validation error: a 422 on the API, widget, mobile and guest endpoints, a redirect back with errors on web forms, and a `failed` inbound email. Enforced centrally when the `Ticket` model is created; imports are exempt. Existing installs are unaffected. See `docs/ticket-access-and-routing.md`.
- **Live chat webhooks.** Outbound webhooks now receive `chat.started`, `chat.assigned`, `chat.transferred`, `chat.message` and `chat.ended`, and the webhook form offers them (workflows already ran on them). The payload is `{"chat": {"session_id", "ticket_id", "status", "agent_id", "department_id"}}`, plus `from_agent_id`/`to_agent_id`/`to_department_id` for a transfer, `reply_id`/`author_type` (`agent` or `visitor`) for a message and `ended_by` for an end. It never carries the visitor's session token (or its hash), the visitor's email or the message body. Upgrade note: admin webhooks receive them only once subscribed, but the endpoint in `escalated.notifications.webhook_url` receives every event, so it now gets these five as well. A subscription stored as `chat.session_started` / `chat.session_ended` receives `chat.started` / `chat.ended`.
- **More workflow triggers.** Workflows can now run on `note.created`, `ticket.unassigned`, `ticket.priority_changed`, `ticket.department_changed`, `ticket.tag_added`, `ticket.tag_removed`, `chat.assigned`, `chat.transferred` and `chat.message`, and the builder offers them. A note or reply written by a workflow does not trigger `note.created` / `reply.created` workflows.

### Changed
- **Event vocabulary (ADR 2026-10-21-event-vocabulary).** The reply workflow trigger is now `reply.created`, the name webhooks already use. The builder offers `reply.created` instead of `ticket.replied`, and workflows fire under it. Upgrade note: run `php artisan migrate`; the new migration rewrites stored workflow `trigger_event` values from legacy names (`ticket.replied`, `internal_note.added`, `internal_note.created`, `tag.added`, `ticket.tagged`, `tag.removed`, `ticket.untagged`, `chat.session_started`, `chat.session_ended`) to their canonical names. Workflows saved under a legacy name keep firing without the migration, and a legacy name posted to the workflow form is stored canonically. `WorkflowLog.trigger_event` records the canonical name from now on.
- Webhook subscriptions saved under any of those legacy names now receive the canonical event (previously only `internal_note.added`, `tag.added` and `tag.removed` were mapped). `Webhook::LEGACY_EVENT_NAMES` now equals the new `Support\EventVocabulary::LEGACY`.

### Fixed
- Test suite: `tests/Feature/Api/SecurityTest.php` no longer fails intermittently. Its tickets took a random `ESC-nnnnn` reference that could collide with another random pick or with a reference generated from a primary key; they now get the model-generated reference, and test emails use a counter instead of `uniqid()`. No runtime change.

## [1.9.6] - 2026-10-20

### Added
- **Escalation rules and automations fire once per ticket.** A new `escalated_rule_executions` table (prefix and `escalated.connection` aware, tenant-scoped) records when a rule or automation acted on a ticket. The sweep skips a ticket the rule has already acted on, and re-arms the rule once the ticket stops matching. An optional `repeat_after_hours` column on `escalation_rules` and `automations` (null by default, meaning once) lets a rule fire again after that many hours while the ticket still matches. Run `php artisan migrate`.

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.3. It keeps its script settings when `embed.js` is placed in the page `<head>`, and Enter no longer picks a stale mention suggestion.
- Workflow, automation and escalation-rule actions that change status, priority, assignee or department now go through the same domain methods as an agent (`changeStatus`, `changePriority`, `assign`, `changeDepartment`). Transitions are checked against `escalated.transitions`, `resolved_at`/`closed_at` are stamped (so `escalated:close-resolved` closes workflow-resolved tickets), activity is logged and the status/priority/assignment/department events, notifications and webhooks fire. A change to the current value is a no-op. A transition the config does not allow, an unknown value, or a missing user or department is logged and skipped; previously the column was written regardless.
- `TicketUpdated` (`ticket.updated` webhooks and workflows) is no longer dispatched for the SLA deadline write when a policy is attached at ticket creation.

### Fixed
- With `escalated.sla.targeted` (and `escalated.sla.enabled`) on, a ticket that changes department now gets the SLA policy the new department would have assigned at creation. A new `ReselectSlaPolicy` listener on `DepartmentChanged` calls `SlaService::reselectPolicy()`, which anchors the new deadlines on the time of the change, clears a deadline the new policy does not set, keeps a recorded first response's deadline and recorded breaches, and leaves resolved and closed tickets alone. Previously the ticket kept the policy it was created under. Hosts with targeted SLAs off are unaffected. `SlaService::selectPolicy()` exposes the creation-time selection.
- One ticket that could not be escalated (already escalated, `waiting_on_customer`, an invalid priority value) aborted `escalated:evaluate-escalations` for every later rule and ticket. Each ticket and action is now isolated: failures are logged and the sweep continues; an already-escalated ticket is skipped.
- Escalation rules and automations re-ran on every sweep, re-adding notes, re-assigning and re-dispatching events every few minutes (see Added).
- A workflow on `ticket.updated` that wrote the ticket (e.g. `snooze_ticket`) re-triggered itself without end. `WorkflowEngine::processEvent()` now has a re-entrancy guard: the same event does not re-run workflows for the same ticket while they are running, and nesting stops at `WorkflowEngine::MAX_DEPTH` (3).
- `TicketEscalated` was dispatched twice per rule escalation, and a manual escalation put the agent's serialized user record into the event's `reason` (broadcast payload and notification). It is now dispatched once; the reason is the rule name for rule escalations and null for manual ones.
- Live chat: the visitor's opening message is now stored as the first chat reply, so it appears in the widget transcript and the agent's chat (it remains the ticket description; no extra `ReplyCreated` is dispatched).
- `GET widget/chat/availability` returns `message` (the key the widget reads) alongside `reason` when chat is disabled.
- Admin Settings passes `supported_settings` listing exactly the keys it saves, so the shared page no longer shows live-chat and widget-appearance controls that were silently discarded.

## [1.9.5] - 2026-10-19

### Changed
- The bundled widget is now `@escalated-dev/escalated` 0.12.2. It hides its Check Status tab when `/config` returns `status_lookup_enabled: false`.

## [1.9.4] - 2026-10-19

### Added
- **Embed the widget, ticket form and live chat on other sites.** List the embedding sites in `escalated.widget.allowed_origins` (`ESCALATED_WIDGET_ALLOWED_ORIGINS`) or the new **Sites that can embed the widget** admin setting (`widget_allowed_origins`); `https://*.example.com` subdomain wildcards are supported. Widget requests from a listed origin get CORS headers (including on 422 and 429 answers), skip the CSRF check and always run as a guest. Requests from any other origin are handled exactly as before. Empty by default, so nothing changes until a site is listed. See `docs/embedding-the-widget.md`.
- `GET {prefix}/widget/embed.js` serves the standalone widget bundle built from `@escalated-dev/escalated`, so other sites need one script tag. `escalated.widget.serve_script` turns the route off.
- Widget tickets and live chats keep host parameters sent as `metadata` (order number, plan, page URL, ...), sanitised to a flat map of short scalar values, plus a server-recorded `embedded_on` origin. `/config` advertises `accepts_metadata: true`.

### Fixed
- The admin settings page now saves the Support Widget settings it already showed (`widget_enabled`, colour, position, greeting, departments). The controller dropped them, so the widget could not be switched on from the UI.
- Live chat `metadata` from the widget was stored unbounded; it is now sanitised like ticket metadata.

## [1.9.3] - 2026-10-14

### Fixed
- Changing a ticket's department no longer throws a `TypeError`. `Ticket::changeDepartment()` dispatched `DepartmentChanged` with the `Department` model where the event takes the department id, so the agent and admin ticket screens, the API macro endpoint, bulk and macro actions, and escalation rules' `change_department` action all failed after the column had been written. The event's signature is unchanged.
- `TicketUnassigned` accepts a string (UUID/ULID) previous agent id, matching `TicketAssigned`. Unassigning a ticket on a host with string user keys threw a `TypeError`. `Ticket::assign()` reports the assignee's model key rather than reading `$user->id`.

## [1.9.2] - 2026-10-14

### Performance
- Read every setting with one query per request instead of one query per key. The shared Inertia props alone read five settings on every page. Settings are memoized per connection and tenant, flushed on writes and at the start of each request, queued job and Octane operation.

## [1.9.1] - 2026-10-13

### Fixed
- Preserve exact account identities, including trailing spaces, across MySQL visibility scopes, account filters and routing conditions.
- Verify department restrictions through customer mobile API tokens used by staff.

### Added
- Opt-in department visibility for agents across ticket queries, policies, API, widget access, bulk actions, reports, notifications, and broadcast authorization. Administrators retain access within their tenant.
- Nullable polymorphic ticket accounts with host resolution hooks, account filters, and independent account visibility for agents.
- Account and ticket-type conditions for routing rules, plus opt-in SLA targets by department and type with deterministic fallback.
- Integration documentation and regression coverage for default behavior, tenant boundaries, separate connections, and custom table prefixes. Run the additive migrations before enabling the new options.

## [1.9.0] - 2026-10-08

This release contains breaking and behaviour changes. Read **Upgrading** below
before deploying.

### Upgrading
- **Ship the shared frontend first.** This release needs
  `@escalated-dev/escalated` ^0.12.0 (the package's `package.json` now asks for
  it). Its verified guest forms and account-scoped channels must be in the host's
  built assets before this backend is deployed, or guest ticket creation and
  tenant broadcasts stop working.
- **Run the migrations.** New migrations add the attachment migration journal,
  tenant namespaces on package tables, verified guest access and the Slack inbox:
  `php artisan migrate`.
- **Laravel 11 hosts need 11.39 or later** (`illuminate/contracts`
  `^11.39|^12.0|^13.0`). Laravel 12 and 13 are unchanged.
- **Attachments are private by default.** The default disk changes from
  `public` to `local` (`ESCALATED_ATTACHMENTS_DISK`), and serialized URLs are
  expiring signed download links that check ticket access. Files uploaded before
  this release stay on the public disk and stay publicly readable until moved:
  run `php artisan escalated:attachments:privatize --from=public --to=local`
  (dry run), then again with `--apply`, then remove any public/CDN copies. See
  `docs/private-attachments.md`. Hosts that disable all package routes must
  register the named `escalated.attachments.download` route themselves.
- **Guest permanent tokens no longer work.** Guest ticket creation, live chat and
  tracking lookup require a one-time code sent to the recipient's mailbox, and
  access is through expiring grants. Existing ticket and chat links stop
  authorizing requests; recipients renew access by verifying their email with
  their ticket reference. Configure outbound mail, a shared cache with atomic
  locks (for example Redis) and the same `APP_KEY` on every worker. See
  `docs/guest-access.md`.
- **Inbound email replies are accepted only from the ticket's requester.** A
  matched email becomes a reply only when `From` is the requester's address, and
  the reply is posted as the requester; the author is never taken from `From`.
  Anything else, including an agent replying to a notification email, opens a
  new ticket instead (it no longer replies to or reopens the matched ticket).
  Agents should reply in the app. Once `ESCALATED_EMAIL_INBOUND_SECRET` is set,
  only the signed Reply-To address on outbound notifications links mail to a
  ticket; replies without it (for example a new email with the reference in the
  subject) open a new ticket.
- **Tenant mode needs staff seats.** `Contracts\TenantResolver` requires
  `isAgent(Model $user, string $tenantId)` and
  `isAdmin(Model $user, string $tenantId)`. `UnconfiguredTenantResolver` returns
  `false` for both, so with `ESCALATED_TENANCY_ENABLED=true` all agent and admin
  access is denied until the host resolver implements seats. Host code that
  checks staff access should call `Escalated\Laravel\Support\StaffAccess::isAgent()`
  / `isAdmin()` / `isStaff()` instead of the `escalated-agent` /
  `escalated-admin` gates directly. Tenancy stays off by default; to adopt it,
  follow `docs/tenancy.md` (backfill with writers paused, then enable).
- **Guest endpoints are rate-limited per client IP** (60 requests, 5
  submissions, 30 replies per minute, shared across browser, widget and mobile).
  Configure trusted proxies, or every guest shares the proxy's budget, and point
  `cache.limiter` at a shared store on multi-server hosts. Hosts that throttle
  upstream can set `ESCALATED_GUEST_RATE_LIMITS_ENABLED=false`.
- **Only the requester can rate a ticket** from the customer portal; other users
  get 403.
- **Requester-facing payloads are allow-listed.** The customer and guest ticket
  pages and the mobile ticket resource no longer include ticket metadata,
  `external_reference`, `chat_metadata` or agent emails/IDs. Host overrides of
  these pages that read those fields must source them elsewhere.
- **Plugin HTTP routes need `@escalated-dev/plugin-runtime` v0.2.0** (HTTP
  contract version 1). Older runtimes get 503 before a plugin handler runs. The
  default `ESCALATED_PLUGINS_RUNTIME_COMMAND` now points at the runtime's
  `build/bin/escalated-plugins.js`. Cookie, Authorization, CSRF and proxy headers
  are no longer forwarded to plugins.

### Added
- **Host account isolation (tenancy, opt-in).** A host-supplied
  `TenantResolver` scopes package records, policies, route bindings, API tokens,
  host identity discovery, reports, scheduled and queued work, broadcasts and
  attachments to the current account, including when host users live on another
  database. `escalated:tenant-backfill` and `escalated:tenant-provision` commands.
  See `docs/tenancy.md`. (#213)
- **Tenant-local staff seats** through `TenantResolver::isAgent/isAdmin` and
  `Support\StaffAccess`, used by the agent/admin middleware, ticket and admin
  policies, API token abilities, shared Inertia props, agent directories,
  workflow assignment, broadcast channels, private attachments and the Slack
  service actor. (#219)
- **Verified, expiring guest access** for guest tickets, chat and tracking
  lookup, with email codes (ten-minute expiry, five attempts) and per-client and
  per-mailbox delivery budgets (`guest_access.challenges_per_client_per_hour`,
  `guest_access.challenges_per_mailbox_per_hour`). See `docs/guest-access.md`.
  (#215, #220)
- **Agent API: create tickets for a requester** (named recipient or host user)
  with metadata, a host-assigned tracking reference and ordered
  shipment/account/order subjects, plus GET/PUT subject endpoints. See
  `docs/agent-ticket-api.md`. (#216)
- **Durable Slack inbound.** Authenticated Slack messages are stored in an
  encrypted inbox and processed by the scheduler into tickets or public thread
  replies, with bounded retries and dead-letter recovery. See
  `docs/slack-inbound.md`. (#218)
- `escalated.guest_rate_limits.enabled` (`ESCALATED_GUEST_RATE_LIMITS_ENABLED`)
  to switch the guest limiters off. (#226)

### Security
- Inbound email replies are accepted only from the ticket's requester, and only
  through the signed Reply-To address when `ESCALATED_EMAIL_INBOUND_SECRET` is
  set. A `From` naming a staff address no longer posts as that agent. (#220)
- Customer portal ratings are limited to the ticket's requester. (#220)
- The guest, customer and mobile ticket payloads are serialized from allow-lists,
  so ticket metadata and agent emails no longer reach requesters. (#220, #224)
- Guest ticket and widget entry points share per-IP request, submission and
  reply quotas; blocked requests get 429 with `Retry-After` before any record is
  created. (#214, #226)
- `TenantReferences` rejects case-variant spellings of identity, reference and
  morph type columns. (#219)

### Fixed
- Slack inbound text too large for a ticket description or reply body is no
  longer dead-lettered as `message_too_large`. The body keeps the leading text
  that fits, cut on a character boundary, with a truncation note, and the full
  text is stored as a private `slack-message.txt` attachment on the ticket or
  reply. Only a failure to store that attachment fails the receipt
  (`attachment_storage_failed`, retried then dead-lettered); retries never
  duplicate it. See `docs/slack-inbound.md`.
- Slack inbound acknowledges authenticated events it does not route (unmapped
  workspaces, channels and direct messages, whitespace-only text, and a second
  app's copy of a recorded message) with 200 `{"ignored": true}` instead of
  403/400/409. Text is no longer capped at 16,384 bytes. Slack entities are
  decoded once before escaping, and a deleted linked ticket fails as
  `ticket_missing` without retrying. See `docs/slack-inbound.md`.
- The plugin HTTP bridge no longer forwards cookie, authorization, XSRF/CSRF or
  proxy headers to plugins, matches SDK `:param` route segments and sends their
  values, and encodes empty `params`/`query` as JSON objects.
- Attachments now use private storage by default and expiring application download
  URLs with ticket authorization, internal-note restrictions and customer token
  limits. A dry-run-first command copies, verifies and removes existing public
  files. See `docs/private-attachments.md` for required upgrade steps.
- Agent performance, CSAT, workload, productivity and requester search now
  resolve host identities on their own database connection. Reports and CSV
  exports no longer join the host users table from Escalated's database.
  Identity lookups honor morph aliases and the configured display column;
  same-named agents retain separate workload series. CI runs the complete
  suite with independent host and package databases to guard this boundary.
- Existence and uniqueness validation now follows the owning model's connection
  for ticket creation, assignment, bulk actions, skills, roles, knowledge-base
  categories, custom fields and mobile identities.
- Agent rankings and CSV exports no longer fail when an assigned agent has no
  first response or resolution yet. (#212)
- The customer and guest ticket pages load the satisfaction rating, so an
  already-rated ticket no longer shows the rating form. (#220, #224)

### Changed
- CI now exercises Laravel 13 on PHP 8.3 and 8.5, plus pinned Laravel 13.8.0
  compatibility. Pest 4 is allowed for the Laravel 13 test toolchain; Laravel
  11/12 retain their Pest 3 compatibility legs. Documentation distinguishes the
  Laravel 13 PHP minimum from the package's Laravel 11/12 minimum.
- The minimum Laravel 11 version is 11.39. (#213)
- The shared frontend dependency is `@escalated-dev/escalated` ^0.12.0, and the
  page and route-name fixtures are refreshed to 0.12.0.

## [1.8.6] - 2026-09-27

### Fixed
- **The workflow Logs page printed each run's actions as raw data.** The shared
  Logs page reads `actions_executed` as a count, as the NestJS reference sends
  it; this package passed the stored array through. `WorkflowController::logs`
  now sends the count, with the list still in `action_details`. (#206)

### Changed
- **The shared frontend is now `@escalated-dev/escalated` ^0.11.9**, whose admin
  and agent panels work on narrow screens: below 1024px the admin sidebar folds
  into a drawer behind a menu button, the agent nav folds into a menu, and
  tables scroll inside their cards instead of widening the page. It also adds
  optional panel theme hooks (`activeText`, `headerBg`, `headerText`,
  `logoTileBg`, `logoTileFg`), set in the host's `EscalatedPlugin` options. No
  backend change is needed; the page-name fixture is refreshed to 0.11.9.

## [1.8.5] - 2026-09-26

### Fixed
- **The Reports dashboard and the Workflows index failed to render.** The shared
  frontend builds links with Ziggy's `route()`, which throws on a name it does not
  know or a missing required parameter, and the throw takes the whole screen down.
  The Reports dashboard linked to `escalated.admin.reports.response-times` and
  `escalated.admin.reports.resolution-times`; this package registered those
  screens as `reports.frt` and `reports.resolution`. Both names now exist, at
  `/reports/response-times` and `/reports/resolution-times`, and the old names and
  URLs keep working.

  The Workflows index linked to `escalated.admin.workflows.logs` with no workflow,
  and the route required one. `GET /workflows/logs` now serves the shared Logs page
  across every workflow, in the shape it reads: `logs` as a list of runs (newest
  100) and `workflows` as `{id, name}` for its filter. It used to be sent a
  paginator and a single workflow, so the page listed nothing useful even when it
  was reached. `?workflow=<id>` narrows it to one workflow, and the per-workflow
  `/workflows/{workflow}/logs` URL of earlier releases redirects there. That route
  is now named `escalated.admin.workflows.workflow-logs`.
- **The advanced report charts drew nothing and the SLA screen threw.** Every chart
  on the report screens reads a list of `{label, value}`; these screens were sent
  ReportingService rows as they are (`bucket`/`count`, `date`/`avg_hours`,
  `period`/`total_breaches`, `group`/`avg`), so each bar was NaN high and the browser
  logged an SVG error per bar. The SLA screen's `at_risk_tickets` was a keyed count
  forecast where the screen filters a list of tickets, which threw and took the screen
  down once it rendered. The agent tables read `agent_id`/`agent_name`, the ranking
  reads `volume`, `avg_frt`, `avg_resolution` and `csat`, and the cohort tabs read
  `name`, `volume`, `avg_resolution`, `breach_rate` and `csat`; none of those were
  sent, and the priority tab was a volume time series. `Support\ReportScreens` now maps
  each screen's data to what it reads, as the Adonis and Django ports already do, and
  the SLA screen lists the open tickets whose next deadline falls in the next 8 hours.
  ReportingService keeps its shapes for the export and API, and gains
  `avg_resolution_hours` on `agentPerformanceRanking()` and
  `ticketCohortsByPriority()`. `tests/Feature/Admin/ReportScreenShapesTest.php` checks
  the shapes with data present.
- **The report period selector did nothing on the advanced reports.** The frontend
  sends the period as `days`; response times, resolution times, SLA trends, agent
  ranking, agent detail, cohorts, comparison and export read only `period`, so choosing 7 days reloaded
  the 30-day report. They now read `days` too, and `period` still wins.

### Added
- **`tests/Feature/RouteNameParityTest.php`**, asserting every route name the
  frontend passes to `route()` is registered, against the list vendored at
  `tests/Fixtures/escalated-route-names.json`. It is the route counterpart of
  `PageNameParityTest`: a controller test that asserts a 200 cannot see a link
  that throws in the browser.

## [1.8.4] - 2026-09-15

### Added
- **Synced mode delivers events through the queue.** `SyncedDriver` dispatches
  `SyncEventToCloud` (5 tries, exponential backoff, `ESCALATED_SYNC_QUEUE` to pick a
  queue) instead of calling the cloud inline with a 15-second timeout, and every event
  carries a stable `event_id` so cloud.escalated.dev ignores redeliveries. A cloud outage
  no longer slows or blocks ticket writes.
- **Cloud to site webhook receiver.** `POST /escalated/cloud/webhook` verifies
  `X-Escalated-Signature` with `ESCALATED_CLOUD_SIGNING_SECRET` and applies
  `ticket.updated` / `ticket.status_changed` from the cloud projection to the local
  ticket through `LocalDriver`, so agent actions taken in the cloud portal reach the
  site. Synced mode is now two-way. The route answers 503 until the secret is set.

### Changed
- The cloud vocabulary translation lives in `Escalated\Laravel\Support\CloudVocabulary`,
  shared by `CloudDriver` and the receiver.

## [1.8.3] - 2026-09-14

### Fixed
- **Cloud mode failed on every call.** `CloudDriver` handed the HTTP response object to
  `hydrateTicket(array)`, so `ESCALATED_MODE=cloud` threw a TypeError before any ticket was
  created, and `HostedApiClient` joined the base URL and endpoint without a slash
  (`/api/v1tickets/7`). The driver now decodes the JSON body, raises a `RequestException` on
  non-2xx responses, translates the cloud vocabulary both ways (`medium`/`critical` ↔
  `normal`/`urgent`, `waiting_on_*` ↔ `waiting`, `ticket_number` → `reference`), reads
  pagination from `meta`, and carries the host requester through `metadata.host_requester_*`
  so `requester_name` resolves to the local user. Cloud mode now has integration tests.

## [1.8.2] - 2026-09-13

### Security
- **Webhook URLs could point at internal addresses.** An admin could save a
  webhook for loopback, a private network or the cloud metadata address, and
  the delivery log showed whatever answered. URLs must now be http(s) and
  resolve only to public addresses. The check runs when a webhook is saved and
  again before every delivery. Delivery connects to the address that was
  checked and does not follow redirects. The workflow `send_webhook` action
  uses the same guard (#183).
- **A customer could subscribe to another customer's ticket channel.** Channel
  authorization compared user ids with `(int)` casts, which turns every ULID
  into `1` and every UUID into `0`, and ignored the requester's type. Ids are
  now compared as strings, and the requester's morph type must match (#185).

### Fixed
- **Webhooks created on the admin Webhooks page never received an event.**
  `DispatchWebhook` sent events only to `notifications.webhook_url`, and the
  dispatcher that fans out to the saved webhooks ran only when a delivery was
  retried by hand. Every event now goes to the active webhooks subscribed to it
  as well as to `webhook_url`. The form's `internal_note.added`, `tag.added` and
  `tag.removed` never matched the names events are sent under. They are now
  `note.created`, `ticket.tag_added` and `ticket.tag_removed`, and webhooks
  saved with the old names still receive them (#183).
- **A custom `table_prefix` broke a fresh install.** The newsletter migrations,
  models and validation rules named `escalated_*` tables directly, so any other
  prefix failed at the newsletter migrations. They now use the configured
  prefix (#184).
- **`scheduling.auto_register` did nothing.** The documented option was never
  read, so SLA checks, delayed workflow actions, snooze wake-ups and the rest
  never ran unless the host scheduled each command by hand. With it on, the
  package adds its recurring commands to the scheduler, and the optional ones
  only when their feature is enabled (#186).
- **Plugin `ctx.store.query` failed outside MySQL.** Filters and `orderBy` used
  `JSON_UNQUOTE(JSON_EXTRACT(...))`, which SQLite and PostgreSQL don't have, and
  MySQL sorted numbers as text. Queries are now written for each driver: SQLite,
  MySQL, MariaDB and PostgreSQL. Numbers compare as numbers, and field names are
  validated before they reach SQL (#187).
- **The widget ignored the knowledge base settings.** It reported the knowledge
  base as enabled and served articles when the admin had turned it off or made
  it private. It now follows both settings, like the customer knowledge base
  (#188).
- **The package read config keys the published config didn't define.**
  - `notifications.webhook_secret` was never set, so requests to `webhook_url`
    went unsigned. It is now `ESCALATED_WEBHOOK_SECRET`.
  - The ticket policy read `escalated.allow_customer_close` instead of
    `escalated.tickets.allow_customer_close`, so customers could never close a
    ticket.
  - `app_name`, `attachments.disk`, `authorization.agent_scope`, the plugin
    runtime options, `marketplace.*` and `version` are now defined, and a
    `null` value falls back to the default instead of being used as is (#189).

## [1.8.1] - 2026-09-13

### Fixed
- **Four report screens were blank.** `ReportController` rendered
  `Escalated/Admin/Reports/FirstResponseTime`, `ResolutionTime`,
  `CohortAnalysis` and `PeriodComparison`; the frontend package ships those
  components as `ResponseTimes`, `ResolutionTimes`, `Cohorts` and `Comparison`.
  Inertia resolves a page name with nothing behind it to nothing rather than to
  an error, so all four returned 200 and rendered an empty panel.

  The existing tests asserted only the status, which is why this survived. They
  now assert the component name as well.

- **The shared workflow builder could not save a workflow, and a saved one ran
  on every ticket.** The builder posts the body fixed in
  escalated-developer-context `domain-model/workflow-admin-contract.md`, and
  `WorkflowController` refused it: `set_department`, `add_note` and
  `insert_canned_reply` failed validation, omitting `conditions` was an error,
  and reorder required `ids`. Worse, `WorkflowEngine` read only the legacy
  `{match, rules}` shape, so a workflow stored as `{"all": [...]}` found no
  rules and matched every ticket it saw.

  Conditions are now read as `{all}`, `{any}`, a flat list or `{match, rules}`,
  and any other non-empty object matches nothing. The engine gains the
  `starts_with`, `ends_with`, `greater_or_equal` and `less_or_equal` operators,
  the `department_id` field, and the `set_department`, `add_note` and
  `insert_canned_reply` actions; `delay` also takes a plain number of minutes
  and `send_webhook` a plain URL. The Form page sends `workflow`,
  `trigger_events`, `action_types` and `operators`, and reorder accepts
  `workflow_ids`. A reply posted by a workflow no longer triggers workflows
  itself, so a canned reply on `ticket.replied` cannot answer itself forever.
  Stored `{match, rules}` workflows and the old action and operator names keep
  working.

### Added
- **`tests/Unit/PageNameParityTest.php`**, asserting every page name this
  package renders resolves to a component. It diffs them against the manifest
  the frontend publishes, vendored at `tests/Fixtures/escalated-pages.json`, and
  names the file each failing name came from. No single repo's tests can see a
  blank screen like the four above on their own: a controller test asserts a
  status, and the frontend never hears the name.

## [1.8.0] - 2026-09-12

### Changed
- **The test suite runs on MySQL and PostgreSQL as well as SQLite.** It had only
  ever seen SQLite, which is the one driver no host deploys on and the one that
  enforces the least. `tests/TestDatabase.php` reads `ESCALATED_TEST_DRIVER`,
  defaulting to SQLite so running the suite locally still needs nothing
  installed; an unrecognised value throws rather than falling back, because a CI
  leg that quietly ran SQLite would report green having tested nothing the
  matrix exists for. `tests/Integration/TestDatabaseDriverTest.php` is the one
  test that notices.

  The `tests/Connection` suite stays on two in-memory SQLite databases whatever
  the driver: what it exercises is Eloquent's connection resolution, which has
  no dialect content, and two empty schemas per test is the only way to tell
  connection routing from schema drift.

### Fixed
- **Every SLA report was a 500 on PostgreSQL.** Eight raw-SQL expressions in
  `ReportingService` compared the boolean columns `sla_first_response_breached`
  and `sla_resolution_breached` against the integer `1`. PostgreSQL rejects
  that outright ("operator does not exist: boolean = integer"); MySQL and SQLite
  store the columns as integers, so neither noticed. A boolean column is already
  a predicate and is now used as one, which every driver accepts.

- **An unknown user id could escape as a `QueryException` instead of the
  documented `InvalidArgumentException`.** `Ticket::assign()`, mention
  resolution, chat assignment and the assignment notification all passed
  whatever id they were given straight to `find()`. An id that cannot be the
  host user's key — a UUID against an integer key, say, or anything else from a
  request — made PostgreSQL and MySQL raise a driver error where SQLite quietly
  returned nothing. A host that handled "not found" would instead surface a 500
  with SQL in it. Lookups now go through `Escalated::findUser()`, which treats an
  impossible id as not found.

- **Three migrations could not be rolled back.**
  - `2026_03_21_000001` passed a complete index name inside the array form of
    `dropIndex()`, which asks Laravel to build a name from it — producing
    `escalated_tickets_escalated_tickets_ticket_type_index`, which no database
    has.
  - `2024_01_01_000011` restored `NOT NULL` on `requester_type` and
    `requester_id` while guest tickets — rows with neither — were still present.
    PostgreSQL and MySQL refuse; SQLite rebuilds the table and lets the nulls
    through. The rows a pre-guest schema cannot hold are now removed first.
  - The same migration dropped `guest_token` while its unique index still named
    it, which SQLite rejects. The index is dropped first.

## [1.7.0] - 2026-09-11

### Added
- **Admin screen for the database connection** at `/admin/settings/database`. Shows which database Escalated is reading and writing (driver, database, ticket count), lists the connections it could use, lets each be probed without committing to it, and switches between them.

  A connection with no Escalated tables cannot be selected. Pointing Escalated at an unmigrated database does not error — the panel comes up with no tickets, no departments and no settings, which reads exactly like data loss — so the server refuses it and the UI disables it with the reason shown.

  `escalated.connection` still wins. Set in config or `.env` it is deployed infrastructure, and the screen is read-only rather than accepting a change the backend would ignore. Precedence: `Escalated::useConnection()` → config → the admin's stored choice.

  The stored choice is a file (`storage/app/escalated/connection.php`), not a settings row. It cannot be a row: the name of the connection cannot live in the database it selects, and an admin pointing Escalated at an empty database would otherwise destroy the only record of how to point it back.

- **`Escalated::useConnection()`** — force a connection for the rest of the process (a queued job, a console command, a test) and restore the previous value. `Escalated::connectionIsPinnedByConfig()` reports whether config has the final say.

## [1.6.0] - 2026-09-11

### Added
- **Configurable database connection.** `escalated.connection` (env `ESCALATED_DB_CONNECTION`) names the connection Escalated's own tables live on. `null` keeps the host application's default connection, which is the historical behaviour and leaves an unconfigured host byte-identical. Every model, migration, query-builder read and transaction in the package follows it.

  Your users table is deliberately not moved: it belongs to the host, and Escalated follows the user model to wherever it already lives. Host user ids were already stored as plain unconstrained columns, so no foreign key has to span the boundary.

  Relations between an Escalated pivot table and the host's users table (department agents, role members, skill agents, ticket followers) cannot be a SQL join once the two are on different connections. They are resolved in two steps when that happens — read the pivot, then load the users by key — so `->agents`, `->followers`, `withCount('agents')`, `attach()`, `sync()` and `detach()` behave the same either way. On a single connection the ordinary join is still issued and nothing changes.

  Setting this on an existing install does not move existing data; migrate the tables first.

## [1.5.1] - 2026-06-04

### Fixed
- CI/build: ignore the `laravel/framework` 11.x security advisories that Composer 2.9+ now excludes during dependency resolution (all released 11.x are affected with no advisory-clean version yet), which was breaking the Laravel 11 compatibility test matrix. Added to this package's root `config.audit.ignore` only — it does **not** propagate to host applications, which govern their own audit policy. No runtime/code changes.

## [1.5.0] - 2026-06-04

### Added
- **Newsletter system** — admin-only broadcast feature: campaigns, recipient lists (static + dynamic segments), reusable templates, and per-recipient deliveries with open/click tracking, one-click unsubscribe, view-in-browser, and ESP bounce/complaint webhooks (Postmark/Mailgun/SES/SendGrid). Sending is driven by the `escalated:newsletters:dispatch` scheduled command, with per-minute rate limiting, retry backoff, and auto-pause on high bounce rates. Disabled by default behind `escalated.enable_newsletters`. The `created_by`/`sent_by`/`added_by` columns are stored UUID-safe so integer/UUID/string-keyed host users all work. (#103, #128)
- **`add_follower` workflow action** — auto-subscribe a host user as a ticket follower from a workflow rule. (#127)
- **Ticket subjects**: attach host-app entities (Project, Customer, asset, …) that a ticket is *about*, distinct from the requester. Models implement the new `Escalated\Laravel\Contracts\TicketSubject` contract (or use the `PresentsAsTicketSubject` trait) to expose a title/subtitle/url/color/icon for the ticket UI. A ticket can reference several subjects via `attachSubject()`/`detachSubject()`/`syncSubjects()`; they're serialized on `TicketResource` as a `subjects[]` array. Agent attach/detach endpoints resolve types strictly against the new `escalated.ticket_subjects.types` allowlist. `subject_id` is stored as a string so integer/UUID/string-keyed host models all work. (#89)
- The current user's permission slugs are now shared with the Inertia frontend as `escalated.permissions` (alongside `is_admin`/`features`), so the UI can gate navigation per-permission. (#129)

### Security
- Newsletter admin routes now **enforce** the seeded permissions: every admin action requires `newsletters.manage`, and send-class actions (saving/updating with a `scheduled`/`sending` status, and test-send) additionally require `newsletters.send`. Previously the permissions were seeded but never checked, so any admin-role user could perform every newsletter action. (#129)

## [1.4.1] - 2026-05-29

### Fixed
- Upgrade safety: add a dedicated migration (`add_routing_columns_to_escalated_skills_table`) that backfills the `routing_tag_ids`/`routing_department_ids` columns. v1.4.0 added them by editing the original `create_escalated_skills_table` migration, which never re-runs on an existing install — so apps upgraded from an earlier version were missing the columns and **every skill create/edit failed** (`Skill::saving()` always writes them). The new migration is guarded by `Schema::hasColumn`, so it is a no-op on fresh installs.
- `AssignTicketRequest` (Admin/Agent assign endpoints) again validates that `agent_id` exists (against the host user key), so an unknown/garbage id returns a clean `422` instead of a `500`. The `integer` rule remains dropped so UUID/string keys are accepted (matching `Api\TicketController`).
- `AssignmentService::__construct()` `$skillRoutingService` is now optional (resolved from the container when omitted), restoring the v1.3.0 `new AssignmentService($manager)` single-argument signature for direct instantiation / subclasses.

### Notes (upgrading from < 1.4.0)
- **`int` → `int|string` widening (UUID/string user-key support).** The `TicketDriver` contract's `assignTicket()` and several public `Ticket` methods (`assign`, `follow`, `unfollow`, `isFollowedBy`, `scopeAssignedTo`) now accept `int|string`. If your app **implements `TicketDriver`** or **subclasses `Ticket`** and type-hinted these parameters as `int`, widen them to `int|string` to avoid a PHP "must be compatible" fatal. Apps that only *call* these methods are unaffected.
- The `TicketAssigned` event's `$agentId` is now `int|string`; for UUID/string-keyed apps the broadcast `agent_id` is a string. Integer-keyed apps are unchanged.

## [1.4.0] - 2026-05-29

### Added
- Custom Ticket Actions: host apps can register agent ticket buttons that dispatch a `TicketCustomActionTriggered` event (with an audit internal note) when clicked, exposed to the agent UI as `customActions` and to the API as `custom_actions`. (#107, #108)
- Auto-detect the host user key type for the package's user-referencing migration columns. `Escalated::userForeignColumn()`/`userMorphs()` now type `user_id`/`assigned_to`/`requester`/`author`/`causer`/pivot columns to match the configured `user_model` — `unsignedBigInteger` for integer keys, string-compatible columns for `HasUuids`/`HasUlids`/string keys — so UUID/string-keyed apps migrate cleanly with no manual edits. Override via the new `escalated.user_key_type` config (`auto` by default). (#112)
- Skills-based ticket routing: assign tickets to agents by matching required skills. (#95)
- Mobile customer and guest support API endpoints. (#104)
- Expanded SSO provider configuration surface. (#96)
- Consume translation strings from the shared `escalated-dev/locale` Composer package so wording stays consistent across every Escalated host plugin. The `EscalatedServiceProvider` now stitches three layers under the `escalated` namespace: the central package (canonical), `lang/vendor/escalated/` in this repository (Laravel-specific overrides), and the host app's `lang/vendor/escalated/` (consumer overrides via `php artisan vendor:publish --tag=escalated-lang`). The package's own `resources/lang/` is retained as a fallback for environments where the central package has not yet been composer-installed.

### Fixed
- Support UUID/string host-app user keys throughout. `SavedView::scopeForUser()` (and every other user-id parameter) now accepts `int|string` instead of hard-typing `int`, fixing a `TypeError` 500 (`Argument #2 ($userId) must be of type int, string given`) that hit apps with non-integer user keys when opening `/support/admin/tickets`. Incoming user ids are no longer cast to `int` anywhere (which corrupted UUIDs). (#110)
- Restrict agent skill assignment to role-bearing users and wrap skill store/update in transactions. (#100)
- Show 2FA recovery codes after successful confirmation. (#97)

### Security
- Bump the transitive `qs` dependency in the demo host-app from 6.15.1 to 6.15.2 to remediate CVE-2026-8723 (NULL pointer dereference). (#113)

## [1.2.1] - 2026-04-18

### Fixed
- Emit Postgres-compatible SQL from `ReportingService` and `ReportController::avgFirstResponseHours`. Previous `TIMESTAMPDIFF(HOUR, ...)` and `DATE_FORMAT(...)` calls (MySQL-only) caused `/support/admin/reports` to 500 on Postgres deployments with `column "hour" does not exist`. Date/time and date-format helpers now branch on driver across `sqlite | pgsql | mysql`. (#60, fixes #59)

### Internal
- Added Docker dev/demo environment under `docker/` (excluded from the Composer dist via `archive.exclude`). `docker compose up --build` boots a Postgres-backed Laravel host with the package installed and a click-to-login picker. (#58)
- Production PSR-4 autoload now includes `Escalated\Laravel\Database\Factories\` so `Model::factory()` resolves at runtime in real installs. Same class of bug as #55. (#58)

## [1.2.0] - 2026-04-18

### Security
- Block SSRF in `WorkflowEngine::actionSendWebhook()` by validating URL scheme and rejecting URLs that resolve to private/reserved IPs (#49)
- Prevent regex injection (ReDoS) in `compareValues()` `matches` operator via `safeRegexMatch()` with pattern validation and a PCRE backtrack limit (#49)
- Enforce strict `in:` validation for `actions.*.type` in `WorkflowController` store/update to prevent arbitrary action type injection (#49)
- Whitelist allowed fields (`subject`, `description`, `ticket_type`, `channel`) in `resolveFieldValue()` default case instead of open `$ticket->{$field}` (#49)
- Apply granular rate limiting: ticket creation `5/min`, chat start `5/min`, chat message `30/min` (#49)
- Add `AuditLog` entries for workflow create/update/delete and report exports (#49)

### Fixed
- Register `Escalated\Laravel\Database\Seeders` namespace in production autoload so `php artisan escalated:install` can run the permission seeder when the package is installed as a dependency (#56)
- Include `url` in attachment serialization (#50)
- Include computed ticket fields in serialization (#51)
- Include chat, context panel, and activity fields in ticket serialization (#52)
- Move expensive computed fields from `$appends` to detail-only serialization to keep list endpoints fast (#53)
- Add missing workflow and workflow log computed fields (#54)

### Internal
- CI: switch `minimum-stability` to `stable` and add `audit.ignore` for two phpunit advisories that were blocking the resolver from selecting any compatible phpunit version (#57)

## [1.1.0] - 2026-04-06

### Fixed
- Dispatch TicketCreated event after reference generation, restore priority cast
- Set ticket status if not present
- Add Notifiable trait to HasTickets trait
- Move reference generation to model hook

## [1.0.0] - 2026-04-06

### Added
- Custom Fields & Forms
- Custom Statuses
- Business Hours & Schedules
- Custom Agent Roles / RBAC
- Audit Log system
- Ticket merging
- Problem/incident linking
- Side conversations
- Agent collision detection
- Light agents support
- Skills-based routing
- Agent capacity management
- Outbound webhooks
- Time-based automations
- Category column on escalation rules
- Knowledge base models, migration, and controllers
- Two-factor authentication backend
- SSO service, controller, and routes
- Data retention purge command and controller
- Email channel service and controller
- Conditions column on custom fields
- Custom objects backend (models, migration, controller)
- CSAT settings controller
- Reporting service and enhanced report controller
- Configurable user display column for agent select
- Show powered-by setting
- Import system with CLI command, admin controller, adapters, and resumability
- Plugin bridge for JSON-RPC communication with SDK-based plugins
- Artisan plugin marketplace command
- Granular permission seeder with default roles
- Expanded ticket search to requester with advanced filter params
- Ticket type categorization with automation support
- SAML validation, JWT validation, and DKIM status check
- Inertia v2 + v3 and Laravel 13 support
- Make Inertia UI optional with core-only boot mode

### Fixed
- Prevent false positive trait detection in addHasTicketsTrait
- Update Inertia render path for Plugins page to match other backends
- Missing use ($prefix) in knowledge base migration closure
- Consistently use configurable table prefix in migrations
- Register LogTicketStatusChange listener for TicketStatusChanged event
- Resolve bugs in model-functions PR
- Pass $prefix to Schema::create closure via use() keyword

### Security
- Fix 6 critical vulnerabilities

## [0.6.0] - 2026-02-18

### Added
- REST API layer with token auth, rate limiting, and full ticket CRUD
- Multi-language (i18n) support with EN, ES, FR, DE translations
- Auto-configure User model during escalated:install

### Fixed
- Enforce token abilities, Gate checks, and validation on API routes

### Security
- Add OWASP security tests and fix remaining vulnerabilities

### Changed
- Reorganize controllers and tests into feature-based subdirectories

## [0.5.0] - 2026-02-11

### Added
- WordPress-style plugin/extension system
- Composer plugin discovery

### Fixed
- Rewrite CI to use standard Laravel package testing pattern
- Resolve CI test failures by registering package autoload-dev paths
- Use idiomatic app/Plugins/Escalated path instead of resources/

## [0.4.0] - 2026-02-09

### Added
- Bulk actions for assigning, changing status/priority, adding tags, closing, or deleting multiple tickets
- Macros for reusable multi-step automations
- Ticket followers with shared notifications
- Satisfaction ratings (1-5 star CSAT with optional comments)
- Pinned internal notes

## [0.1.9] - 2026-02-08

### Security
- Fix critical SSRF, XSS, auth bypass and high-severity vulnerabilities

## [0.1.8] - 2026-02-08

### Added
- Inbound email system with Mailgun, Postmark, AWS SES, and IMAP adapters
- Admin settings override for all inbound email adapter credentials with config/env fallback

### Fixed
- Resolve all test failures for testbench compatibility

## [0.1.7] - 2026-02-08

### Added
- Admin ticket management and configurable reference prefix

## [0.1.6] - 2026-02-08

### Added
- EscalatedSettings model, admin settings, guest tickets

## [0.1.5] - 2026-02-08

### Fixed
- Resolve ticket 404s and enhance install command

## [0.1.4] - 2026-02-08

### Fixed
- Register event listeners individually instead of as arrays
- Prevent customer {ticket} wildcard from matching agent/admin paths

## [0.1.3] - 2026-02-08

### Added
- Restore Ticketable interface, add Inertia prop sharing

## [0.1.2] - 2026-02-08

### Fixed
- Replace Ticketable type hints with Model for better DX

## [0.1.1] - 2026-02-07

### Fixed
- Add date prefixes to migrations for correct dependency ordering

## [0.1.0] - 2026-02-07

### Added
- Initial release of Escalated Laravel package
- Ticket lifecycle management (create, assign, reply, resolve, close, reopen)
- SLA engine with per-priority targets and breach detection
- Escalation rules with condition-based automation
- Agent dashboard with filters, bulk actions, internal notes, canned responses
- Customer portal for self-service ticket management
- Admin panel for departments, SLA policies, escalation rules, tags, and reports
- File attachments with configurable storage
- Activity timeline and audit logging
- Email notifications with webhook support
- Department routing with round-robin auto-assignment
- Tagging system with colored tags
- Frontend moved to @escalated-dev/escalated npm package

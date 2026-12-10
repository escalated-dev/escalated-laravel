# Agent reply by email

Staff can answer a ticket notification from their own mailbox. The reply
posts on the ticket as them, and the customer is emailed as for a reply
typed in the app. Off by default.

## Turning it on

```env
ESCALATED_INBOUND_EMAIL=true
ESCALATED_EMAIL_INBOUND_SECRET=a-long-random-string
ESCALATED_EMAIL_DOMAIN=support.example.com   # the domain your inbound provider receives
ESCALATED_AGENT_EMAIL_REPLIES=true
```

The inbound secret signs the reply addresses, so without it no agent address
is issued and the switch on the Settings page is hidden with a note. The
other options can be set in config or on **Admin > Settings > Inbound email**;
a value saved there wins over config. Once the page has been saved, changing
the env value has no effect until the setting is changed back on the page.

| Setting key | Config key (`escalated.inbound_email.`) | Default |
|---|---|---|
| `agent_replies_enabled` | `agent_replies.enabled` | `false` |
| `agent_replies_require_authentication` | `agent_replies.require_authentication` | `true` |
| `agent_replies_allowed_domains` | `agent_replies.allowed_domains` | `[]` (any domain) |
| `agent_replies_notify_on_rejection` | `agent_replies.notify_on_rejection` | `true` |
| (config only) | `agent_replies.trusted_authserv_ids` | `[]` |
| `reopen_on_requester_reply` | `reopen_on_reply.requester` | `always` |
| `reopen_on_agent_reply` | `reopen_on_reply.agent` | `never` |
| `strip_quoted_requester_replies` | `strip_quoted_requester_replies` | `false` |

A host that replaces the whole `inbound_email` config array gets these
defaults for any key it leaves out.

## What changes in outgoing mail

While the option is on, every ticket notification sent to a staff member who
is not the ticket's requester carries a Reply-To bound to that person:

```
reply+{ticketId}.a{userId}.{mac}@{domain}
mac = first 16 hex characters of HMAC-SHA256("{ticketId}|{userId}|agent", inbound_secret)
```

Customers, and staff who are the requester, keep the ticket's Reply-To
(`reply+{ticketId}.{hmac8}@{domain}`), unchanged. With the option off, every
notification keeps exactly the Reply-To it had before.

Notifications also start with a marker line, `##- Reply above this line -##`
(translated), and staff copies add: "Reply to this email to answer the
customer, or start with #note for an internal note." The marker is added only
while agent replies or requester stripping are on.

User ids are written into the address as they are, so they must match
`[A-Za-z0-9-]{1,64}`; a user whose id does not keeps the ticket's Reply-To.
With UUID ids the local part is about 70 characters, over the 64 that RFC
5321 allows. Many servers accept longer local parts, but this has not been
checked against each provider: send a test reply through your inbound
provider and your agents' mail clients before relying on it.

## What happens to an incoming reply

After the out-of-office check (an auto-reply is ignored as before, with no
notice), a message whose To, Delivered-To or X-Original-To has the agent
address shape is handled here and never opens a ticket. In order:

| Check | Rejection reason | Notice |
|---|---|---|
| The address MAC verifies | `invalid_address` | no |
| The user it names exists | `unknown_user` | no |
| The ticket it names exists | `ticket_not_found` | yes |
| `From` equals the user's stored email (case-insensitive) | `sender_mismatch` | yes |
| The user passes the agent or admin gate and may reply to the ticket (department visibility and account scoping apply) | `no_access` | yes |
| The `From` domain is in `allowed_domains`, when the list is set | `domain_not_allowed` | yes |
| Sender authentication passes, when `require_authentication` is on | `not_authenticated` | yes |
| Text is left after the quoted history is cut | `empty_body` | yes |

Identity comes from the signed address. `From` and sender authentication only
confirm it.

A rejected message is kept in `escalated_inbound_emails` with status
`rejected` and the reason in `error_message`, and is logged as a warning. The
notice goes to the address stored on the user's account, never to the `From`
address, at most three per person per hour, and only while
`notify_on_rejection` is on. It is marked `Auto-Submitted: auto-generated` and
has no signed Reply-To, so answering it cannot post anything.

An accepted reply is posted with `TicketService::reply()`, so `ReplyCreated`
fires and the requester is emailed as usual. Attachments are stored on the
reply with the usual limits. The ticket's status then follows
`reopen_on_reply.agent` (default `never`).

### Internal notes

If the first non-empty line of the reply is `#note` (on its own, any case),
that line is removed and the rest is saved as an internal note. Notes notify
no customer and never reopen the ticket.

### An agent writing to the ticket's address

A staff member who replies to the ticket's own Reply-To (for example a copy
they received as a follower before the option was on) gets the behaviour
from before: the message opens a new ticket. Only the agent address posts.

## Sender authentication

The rule: DMARC passes for the `From` domain, or SPF and DKIM both pass for
domains aligned with it. "Aligned" is taken as the `From` domain itself or a
subdomain of it (DMARC's relaxed mode without the public suffix list).

Where each adapter gets the results:

| Adapter | Source |
|---|---|
| SES | The receipt verdicts in the SNS notification (`receipt.spfVerdict`, `dkimVerdict`, `dmarcVerdict`). AWS signs the notification. The SPF domain is the envelope sender (`mail.source`); a DKIM domain is known only when the message has exactly one `DKIM-Signature`, so in practice SES replies pass on DMARC. |
| Postmark | The first `Authentication-Results` in the payload's `Headers` list. |
| Mailgun | The first `Authentication-Results` in `message-headers`. |
| IMAP | The topmost `Authentication-Results` header of the stored message. |

The first header is the one the receiving server added; anything below it
arrived with the message. If your provider does not add its own
`Authentication-Results`, the first one may have been written by the sender.
Set `agent_replies.trusted_authserv_ids` to the name your receiving server
writes at the start of the header (for example `mx.example.com`) and any
other header is ignored. Check a real message from your provider before
turning `require_authentication` off or leaving the list empty.

## Quoted history

An agent's emailed reply is always cut at the quoted message. A requester's
is cut when `strip_quoted_requester_replies` is on; new tickets are never cut,
so a forwarded message keeps its history.

The cut is made at the first of:

1. the marker line (any line between `##-` and `-##`, so every language works);
2. `-----Original Message-----`;
3. `On <date>, <name> wrote:`, also wrapped over two or three lines or quoted with `>`;
4. Outlook's `From:` line followed within four lines by `Sent:` or `Date:`, with the `____` rule above it.

Items 2 to 4 are also recognised in German, French, Spanish, Dutch and
Italian. HTML-only replies are cut at Gmail's `gmail_quote`, Apple Mail's
`blockquote type="cite"`, Outlook's `divRplyFwdMsg` / `appendonsend` or
border-top header block, or text matching the lines above; markup above the
cut is kept. If nothing is left above the cut, a requester's reply is kept
whole and an agent's is rejected (`empty_body`).

## Porting notes

Laravel is the reference for this feature. The pieces, with names other
backends should keep:

- `MessageIdUtil::buildAgentReplyTo` / `verifyAgentReplyTo` / `isAgentReplyTo` — the address format and MAC above. Compare MACs in constant time and lower-case the MAC before comparing.
- `SenderAuthentication` — RFC 8601 parsing (comments removed, first header only), the SES mapping and the `passes()` rule.
- `QuotedReply` — the cut rules above. Tests use the fixtures in `tests/Fixtures/email-replies`.
- `InboundEmailSettings` — setting key, config key and default for every option.
- `InboundEmailService::processAgentReply` — the checks in the order of the table above, the rejection codes, and the notice rate limit (3 per person per hour).

# Inbound email

## Inbound Email

Escalated can create and reply to tickets from incoming emails. Supports **Mailgun**, **Postmark**, **AWS SES** webhooks, and **IMAP** polling as a fallback.

### How It Works

1. An external email service receives an email at your support address (e.g., `support@yourapp.com`)
2. The service forwards the email to your application via webhook (or IMAP polling fetches it)
3. Escalated normalizes the payload into an `InboundMessage` DTO via the adapter
4. The `InboundEmailService` processes the message:
   - **Thread matching**: when `ESCALATED_EMAIL_INBOUND_SECRET` is set, only the signed Reply-To address (`reply+{id}.{hmac8}@domain`) that outbound notifications carry identifies a ticket. Without a secret, the `In-Reply-To` / `References` headers and the subject reference (e.g., `[ESC-00001]`) are used instead
   - **Agent replies**: while agent reply by email is on, a message sent to a staff member's own signed Reply-To (`reply+{id}.a{userId}.{mac16}@domain`) posts on the ticket as that staff member, or is rejected. It never opens a ticket. See [Agent reply by email](agent-email-replies.md)
   - **Sender check**: a threaded email becomes a reply only when the `From` address is the ticket's requester (the guest email, or the requester user's email). The reply is posted as that requester. A requester user who must verify their address (`MustVerifyEmail`) and has not is treated as a different sender. Staff identity is never taken from the `From` header alone
   - **Match found**: adds a reply to the existing ticket; reopens a resolved or closed ticket as `reopen_on_reply.requester` says (default: always)
   - **No match, or a sender who is not the requester**: creates a new ticket — if the sender is a registered user (with a verified address, when the user model requires that) they become the requester, otherwise a guest ticket is created
5. Every inbound email is logged to `escalated_inbound_emails` for audit

### Enable Inbound Email

```env
ESCALATED_INBOUND_EMAIL=true
ESCALATED_INBOUND_ADDRESS=support@yourapp.com
```

`ESCALATED_INBOUND_EMAIL` (`escalated.inbound_email.enabled`) is the master
switch: it registers the webhook routes and, for IMAP, the polling schedule.
While it is off, the admin Settings page shows a note in place of the inbound
email controls.

With it on, the **Inbound email** section of Admin > Settings takes over: the
switch there can turn inbound email off at runtime (the webhooks answer 404),
and the provider, support address and credentials saved there win over the
`.env` values. Choosing **IMAP** there schedules `escalated:poll-imap` when
schedule auto-registration is on (in tenant mode the config adapter decides,
and the command checks each account's settings).

The support address is used as the recipient of the SNS subscription
confirmation; incoming mail is matched to tickets by its headers, not by the
address it was sent to.

### Adapter Setup

#### Mailgun

```env
ESCALATED_INBOUND_ADAPTER=mailgun
ESCALATED_MAILGUN_SIGNING_KEY=your-mailgun-signing-key
```

Configure a Mailgun Route to forward inbound emails to:

```
POST https://yourapp.com/support/inbound/mailgun
```

The signing key is in your Mailgun dashboard under **Settings > API Keys > HTTP Webhook Signing Key**. Requests are verified via HMAC-SHA256 signature.

#### Postmark

```env
ESCALATED_INBOUND_ADAPTER=postmark
ESCALATED_POSTMARK_INBOUND_TOKEN=your-postmark-inbound-token
```

Configure an Inbound Webhook in your Postmark server settings pointing to:

```
POST https://yourapp.com/support/inbound/postmark
```

The token is sent in the `X-Postmark-Token` header and verified on each request.

#### AWS SES

```env
ESCALATED_INBOUND_ADAPTER=ses
ESCALATED_SES_TOPIC_ARN=arn:aws:sns:us-east-1:123456789:your-topic
```

No region is needed for SNS: the topic ARN already names it, and signatures
are checked against Amazon's signing certificate. The region is used only to
read mail stored in S3 (below).

1. Configure SES to receive emails and publish to an SNS topic
2. Create an HTTPS subscription on the SNS topic pointing to:
   ```
   POST https://yourapp.com/support/inbound/ses
   ```
3. Escalated auto-confirms the SNS subscription and verifies message signatures using Amazon's certificate

An SNS receipt-rule action carries the raw message inside the notification,
which SNS limits to about 150 KB, so larger mail (most mail with attachments)
does not arrive. For that, use an **S3 action with an SNS topic** instead:
SES stores the message in a bucket and the notification names the object.
Escalated then reads it from that bucket:

```env
ESCALATED_SES_S3_BUCKET=acme-inbound-mail
ESCALATED_SES_S3_REGION=us-east-1          # the bucket's region; defaults to ESCALATED_SES_REGION
ESCALATED_SES_S3_KEY=AKIA...               # defaults to AWS_ACCESS_KEY_ID
ESCALATED_SES_S3_SECRET=...                # defaults to AWS_SECRET_ACCESS_KEY
# ESCALATED_SES_S3_SESSION_TOKEN=...       # defaults to AWS_SESSION_TOKEN
```

Grant `s3:GetObject` only for the prefix where SES stores mail. Use a receipt
rule that stores the raw MIME message. Escalated does not decrypt messages
encrypted on the client by the SES receipt action. The built-in client signs
requests with Signature Version 4 and reads credentials from the settings
above. It does not look up instance profile credentials.

Only the configured bucket is read. Set the bucket region correctly, since
the client refuses redirects. If the read fails, returns an empty or partial
response, or exceeds 40 MiB, the webhook returns 500 so SNS can retry.
With no bucket configured or a different bucket in the notification, the
adapter logs a warning and processes the notification without the body.
Set an S3 lifecycle rule to expire stored messages. Escalated does not delete them.

An SNS action with **Base64** encoding is also read correctly now.

#### IMAP (Fallback)

For providers without webhook support, poll via IMAP:

```env
ESCALATED_INBOUND_ADAPTER=imap
ESCALATED_IMAP_HOST=imap.gmail.com
ESCALATED_IMAP_PORT=993
ESCALATED_IMAP_ENCRYPTION=ssl
ESCALATED_IMAP_USERNAME=support@yourapp.com
ESCALATED_IMAP_PASSWORD=your-app-password
ESCALATED_IMAP_MAILBOX=INBOX
```

Schedule the poll command:

```php
Schedule::command('escalated:poll-imap')->everyMinute();
```

Each run takes up to 50 unread messages, oldest first (`--limit=50`); the rest
stay unread for the next run. A message is marked read once there is a record of
the outcome in `escalated_inbound_emails`, a failed one included, so one bad
message is not tried forever. To try it again, mark it unread in the mailbox.
For a message that could not be read, `error_message` starts with its UID and
the mailbox's UIDVALIDITY (`IMAP UID 42, UIDVALIDITY 1700000000`), so it can be
found there. A message whose header, body or attachment could not be downloaded
counts as one that could not be read. `--dry-run` lists messages and leaves them
unread. A `--limit` that is not a whole number of 1 or more is an error.

One run at a time polls a mailbox; a run that starts while another is still
going says so and ends successfully. A run that cannot keep its hold on the
mailbox stops before its next message, prints a warning and exits with a
failure code; the messages it did not get to stay unread. The hold is kept in
the default cache store (a store that does not accept it makes the command
fail), so when several servers poll the same mailbox they must share that store.
A run that was killed holds the mailbox for at most 15 minutes.

Use a store with atomic locks: `redis`, `memcached`, `dynamodb`, `database`
or `file`. The `storage` store has none, so two runs that start at the same
moment can both take the mailbox. The `apc`, `session`, `array` and `null`
stores are not shared between command runs, so with them runs are not kept
apart.

### Webhook URL

```
POST /{prefix}/inbound/{adapter}
```

Where `{prefix}` is your configured route prefix (default: `support`) and `{adapter}` is `mailgun`, `postmark`, or `ses`. These routes use the `api` middleware (no CSRF, no auth).

All three webhook URLs are accepted whichever provider is selected; each one
rejects a request that does not carry its own signature or token, so a
provider whose credentials are not set receives nothing. The selected provider
decides IMAP polling and which credentials the Settings page shows.

Changing the IMAP host, port or encryption in Settings asks for the IMAP
password again.

### Processing Features

- **Thread detection** via the signed Reply-To address, or (without an inbound secret) the `In-Reply-To` / `References` headers and subject reference pattern (`[ESC-00001]`); replies are accepted only from the ticket's requester
- **Guest tickets** for unknown senders — display name derived from email (e.g., `john.doe@example.com` → `John Doe`)
- **Subject sanitization** — strips `RE:`, `FW:`, `FWD:` prefixes (including stacked)
- **HTML sanitizing** — HTML bodies keep ordinary formatting only: a fixed list of tags, attributes, style properties and URL schemes (`http`, `https`, `mailto`, `tel`, `cid`, inline images). The allowlist is in `src/Mail/HtmlSanitizer.php`
- **One sender** — text in a quoted display name or a comment is never read as the address. A `From` header with several mailboxes, or (SES) one that differs from the received header, or (Postmark) one that differs from `FromFull`, has no identified sender: it becomes a guest ticket with no email address and no requester, also when guest tickets go to a shared account, so nobody is sent customer mail for it
- **HTML fallback** — uses stripped HTML body when plain text is empty
- **Duplicate detection** — skips messages with duplicate `Message-ID` headers
- **Attachment handling** — stores attachments respecting `max_attachment_size_kb` and `max_attachments_per_reply`
- **Auto-reopen** — reopens resolved/closed tickets when the requester replies via email; configurable per kind of reply with `escalated.inbound_email.reopen_on_reply` (see below)
- **Quoted history** — an agent's emailed reply is cut at the quoted message; a requester's is cut too when `strip_quoted_requester_replies` is on (see [Agent reply by email](agent-email-replies.md#quoted-history))
- **Audit logging** — every inbound email recorded in `escalated_inbound_emails` with status tracking

### Custom Adapter

Implement the `InboundAdapter` interface:

```php
use Escalated\Laravel\Mail\Adapters\InboundAdapter;
use Escalated\Laravel\Mail\InboundMessage;
use Illuminate\Http\Request;

class MyAdapter implements InboundAdapter
{
    public function parseRequest(Request $request): InboundMessage
    {
        return new InboundMessage(
            fromEmail: $request->input('from'),
            fromName: $request->input('name'),
            toEmail: $request->input('to'),
            subject: $request->input('subject'),
            bodyText: $request->input('text'),
            bodyHtml: $request->input('html'),
            messageId: $request->input('message_id'),
            inReplyTo: $request->input('in_reply_to'),
        );
    }

    public function verifyRequest(Request $request): bool
    {
        return $request->header('X-Secret') === config('services.my_adapter.secret');
    }
}
```

### Inbound Email Environment Variables

| Variable | Default | Description |
|----------|---------|-------------|
| `ESCALATED_INBOUND_EMAIL` | `false` | Enable inbound email |
| `ESCALATED_INBOUND_ADAPTER` | `mailgun` | Default adapter |
| `ESCALATED_INBOUND_ADDRESS` | `support@example.com` | Support email address |
| `ESCALATED_MAILGUN_SIGNING_KEY` | — | Mailgun webhook signing key |
| `ESCALATED_POSTMARK_INBOUND_TOKEN` | — | Postmark inbound token |
| `ESCALATED_SES_REGION` | `us-east-1` | AWS SES region |
| `ESCALATED_SES_TOPIC_ARN` | — | AWS SNS topic ARN |
| `ESCALATED_SES_S3_BUCKET` | — | Bucket an SES S3 action stores mail in (off when unset) |
| `ESCALATED_SES_S3_REGION` | `ESCALATED_SES_REGION` | Region of that bucket |
| `ESCALATED_SES_S3_KEY` / `_SECRET` / `_SESSION_TOKEN` | `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_SESSION_TOKEN` | Credentials with `s3:GetObject` on the bucket |
| `ESCALATED_IMAP_HOST` | — | IMAP server hostname |
| `ESCALATED_IMAP_PORT` | `993` | IMAP server port |
| `ESCALATED_IMAP_ENCRYPTION` | `ssl` | IMAP encryption |
| `ESCALATED_IMAP_USERNAME` | — | IMAP username |
| `ESCALATED_IMAP_PASSWORD` | — | IMAP password |
| `ESCALATED_IMAP_MAILBOX` | `INBOX` | IMAP mailbox to poll |
| `ESCALATED_AGENT_EMAIL_REPLIES` | `false` | Let staff reply to notifications from their mailbox |
| `ESCALATED_AGENT_EMAIL_REPLIES_REQUIRE_AUTH` | `true` | Require DMARC (or aligned SPF and DKIM) on agent replies |
| `ESCALATED_AGENT_EMAIL_REPLIES_TRUSTED_AUTHSERV_IDS` | — | Comma-separated authserv-ids whose `Authentication-Results` header is trusted (Postmark, Mailgun, IMAP). Empty: those adapters' agent replies fail sender authentication. See [agent-email-replies.md](agent-email-replies.md#setting-up-sender-checks) |
| `ESCALATED_REOPEN_ON_REQUESTER_REPLY` | `always` | `always`, `resolved_only` or `never` |
| `ESCALATED_REOPEN_ON_AGENT_REPLY` | `never` | `always`, `resolved_only` or `never` |
| `ESCALATED_STRIP_QUOTED_REQUESTER_REPLIES` | `false` | Cut quoted history from requester replies |

### Reopening on an emailed reply

`escalated.inbound_email.reopen_on_reply` decides what an emailed reply does
to a resolved or closed ticket, separately for the requester's replies and
for staff replies by email:

| Value | Resolved ticket | Closed ticket |
|-------|-----------------|---------------|
| `always` | reopened | reopened |
| `resolved_only` | reopened | left closed |
| `never` | left resolved | left closed |

The defaults, `requester => always` and `agent => never`, keep the earlier
behaviour. Admin > Settings can change both; a saved value wins over config.
A ticket whose configured transitions refuse the reopen is left as it is. An
internal note sent by email (`#note`) never reopens.

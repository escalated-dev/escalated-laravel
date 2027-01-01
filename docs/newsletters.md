# Newsletters

## Newsletters (optional, disabled by default)

An admin-only broadcast feature for sending Markdown emails to contacts. Disabled by default — when off, no newsletter routes, controllers, or scheduler hooks register.

```env
ESCALATED_ENABLE_NEWSLETTERS=true
ESCALATED_NEWSLETTER_DEFAULT_FROM=hi@example.com
ESCALATED_NEWSLETTER_DEFAULT_THEME=default
```

Add a Laravel scheduler entry in `app/Console/Kernel.php`:

```php
$schedule->command('escalated:newsletters:dispatch')->everyMinute()->withoutOverlapping();
```

Then re-seed permissions to attach `newsletters.manage` and `newsletters.send` to the Admin role:

```bash
php artisan db:seed --class=Escalated\\Laravel\\Database\\Seeders\\PermissionSeeder
```

Custom themes live in `resources/views/vendor/escalated/newsletters/themes/<slug>.blade.php`.

ESP webhook endpoints for outbound events:

- `POST /escalated/webhooks/newsletter/postmark`
- `POST /escalated/webhooks/newsletter/mailgun`
- `POST /escalated/webhooks/newsletter/ses`
- `POST /escalated/webhooks/newsletter/sendgrid`

### Webhook verification

Each endpoint checks that a request comes from the provider and answers 403
until its key is set. Bounces and complaints are not recorded before then.

| Provider | Set | Where the value comes from |
|----------|-----|----------------------------|
| Postmark | `ESCALATED_POSTMARK_INBOUND_TOKEN` (shared with inbound email) | A secret you choose. Send it from Postmark as the custom header `X-Postmark-Token`, or add `?token=<secret>` to the webhook URL. Events are matched to their mail when the default mailer uses Laravel's `postmark` or `smtp` transport, not a `failover` or `roundrobin` mailer over SMTP. |
| Mailgun | `ESCALATED_MAILGUN_SIGNING_KEY` (shared with inbound email) | The HTTP webhook signing key of your Mailgun account. |
| Amazon SES | `ESCALATED_NEWSLETTER_SES_TOPIC_ARN` | The ARN of the SNS topic that carries the SES events. Falls back to the inbound email topic. Leave "raw message delivery" off: raw messages are not signed. The subscription is confirmed automatically once the ARN is set; if that fails, the endpoint answers 503 and SNS tries again. |
| SendGrid | `ESCALATED_NEWSLETTER_SENDGRID_PUBLIC_KEY` | Turn on the signed event webhook in SendGrid and copy its verification key. |

If you published `config/escalated.php`, add the `newsletters.webhooks` block
from the package's config file. Without it the SES topic and SendGrid key are
not read from the environment.

## Click tracking

Links in a newsletter go through `/escalated/n/c/{token}`, which redirects only
to links that were in the mail: each one is signed with `APP_KEY`. After changing
`APP_KEY`, keep the old key in `APP_PREVIOUS_KEYS`, or links in mail already sent
stop working. An unsigned link, from mail sent before links were signed, still
works while its newsletter, contact and content are unchanged. A template edited
after the mail was sent counts as changed.

Previews, test mails and the "view in browser" page have direct links, so clicks
there are not counted.

## Opt-outs

Contacts who opted out, and addresses that bounced or complained, are left out
when a newsletter is planned and checked again right before each mail. One that
was planned but not mailed for that reason has the delivery status `suppressed`.

## Editing

Drafts and scheduled newsletters can be edited. Changing a scheduled one needs
`newsletters.send`, since it goes out as it stands.

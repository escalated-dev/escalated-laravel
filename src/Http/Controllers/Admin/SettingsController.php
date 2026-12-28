<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\EscalatedSettings;
use Escalated\Laravel\Support\InboundEmailSettings;
use Escalated\Laravel\Support\RecurringCommands;
use Escalated\Laravel\Support\SecretMask;
use Escalated\Laravel\Support\WidgetOrigins;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    /** Settings shown masked, never sent back or kept in the session. */
    private const SENSITIVE_KEYS = ['mailgun_signing_key', 'postmark_inbound_token', 'imap_password'];

    /** The inbound email settings, which need escalated.inbound_email.enabled. */
    protected const INBOUND_KEYS = [
        'inbound_email_enabled', 'inbound_email_adapter', 'inbound_email_address',
        'mailgun_signing_key', 'postmark_inbound_token', 'ses_topic_arn',
        'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password', 'imap_mailbox',
        ...self::AGENT_REPLY_KEYS,
        'reopen_on_requester_reply', 'reopen_on_agent_reply', 'strip_quoted_requester_replies',
    ];

    /** Agent reply by email, which also needs escalated.email.inbound_secret. */
    protected const AGENT_REPLY_KEYS = [
        'agent_replies_enabled', 'agent_replies_require_authentication',
        'agent_replies_allowed_domains', 'agent_replies_notify_on_rejection',
        'agent_replies_trusted_authserv_ids',
    ];

    public function __construct(
        protected EscalatedUiRenderer $renderer,
    ) {}

    public function index(): mixed
    {
        $supported = array_keys($this->rules());
        $inboundNotice = null;
        $agentRepliesNotice = null;

        // ESCALATED_INBOUND_EMAIL registers the webhook routes and the IMAP
        // schedule; without it the inbound settings could not take effect,
        // so the page shows a note instead of controls that do nothing.
        if (! config('escalated.inbound_email.enabled', false)) {
            $supported = array_values(array_diff($supported, self::INBOUND_KEYS));
            $inboundNotice = __('Inbound email is switched off in the application config. Set ESCALATED_INBOUND_EMAIL=true (escalated.inbound_email.enabled) to receive email, then choose the provider here.');
        } elseif ((string) config('escalated.email.inbound_secret', '') === '') {
            // Agent reply addresses are signed with the inbound secret; with
            // none set they cannot be issued, so the switch would do nothing.
            $supported = array_values(array_diff($supported, self::AGENT_REPLY_KEYS));
            $agentRepliesNotice = __('Agent replies by email need a signing secret. Set ESCALATED_EMAIL_INBOUND_SECRET (escalated.email.inbound_secret) in the application config to turn them on here.');
        }

        return $this->renderer->render('Escalated/Admin/Settings', [
            'settings' => $this->getSettings(),
            // Exactly the keys update() saves. The shared Settings page hides
            // the controls this host does not store (the other live chat
            // options and widget appearance live elsewhere here) instead of
            // discarding them.
            'supported_settings' => $supported,
            'inbound_email_notice' => $inboundNotice,
            'agent_replies_notice' => $agentRepliesNotice,
            // Warns when the recurring commands are not running.
            'scheduler' => RecurringCommands::status(),
            // Settings that have a page of their own, linked from this one.
            'setting_pages' => $this->settingPages(),
        ]);
    }

    /**
     * The settings this page saves. Every key is optional so another page can
     * save just its own (Admin/Settings/TwoFactor posts only
     * `two_factor_required`); a key that is sent is still validated, and keys
     * left out keep their stored value.
     */
    protected function rules(): array
    {
        return [
            'guest_tickets_enabled' => ['sometimes', 'required', 'boolean'],
            'allow_customer_close' => ['sometimes', 'required', 'boolean'],
            'auto_close_resolved_after_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:365'],
            'max_attachments_per_reply' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'max_attachment_size_kb' => ['sometimes', 'required', 'integer', 'min:512', 'max:102400'],
            'ticket_reference_prefix' => ['sometimes', 'required', 'string', 'max:10', 'alpha_num'],
            'show_powered_by' => ['sometimes', 'boolean'],
            'inbound_email_enabled' => ['sometimes', 'boolean'],
            'inbound_email_adapter' => ['sometimes', 'string', 'in:mailgun,postmark,ses,imap'],
            'inbound_email_address' => ['sometimes', 'nullable', 'email', 'max:255'],
            'mailgun_signing_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postmark_inbound_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ses_topic_arn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'imap_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'imap_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'imap_encryption' => ['sometimes', 'nullable', 'string', 'in:ssl,tls,none'],
            'imap_username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'imap_password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'imap_mailbox' => ['sometimes', 'nullable', 'string', 'max:255'],
            'agent_replies_enabled' => ['sometimes', 'boolean'],
            'agent_replies_require_authentication' => ['sometimes', 'boolean'],
            'agent_replies_notify_on_rejection' => ['sometimes', 'boolean'],
            'agent_replies_allowed_domains' => ['sometimes', 'nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (InboundEmailSettings::parseDomains($value) as $domain) {
                    if (! preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain)) {
                        $fail(__('":domain" is not a domain name.', ['domain' => $domain]));
                    }
                }
            }],
            'agent_replies_trusted_authserv_ids' => ['sometimes', 'nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (InboundEmailSettings::parseDomains($value) as $id) {
                    if (! preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?$/', $id)) {
                        $fail(__('":id" is not a mail server name.', ['id' => $id]));
                    }
                }
            }],
            'reopen_on_requester_reply' => ['sometimes', 'string', 'in:'.implode(',', InboundEmailSettings::REOPEN_MODES)],
            'reopen_on_agent_reply' => ['sometimes', 'string', 'in:'.implode(',', InboundEmailSettings::REOPEN_MODES)],
            'strip_quoted_requester_replies' => ['sometimes', 'boolean'],
            'knowledge_base_enabled' => ['sometimes', 'boolean'],
            'knowledge_base_public' => ['sometimes', 'boolean'],
            'knowledge_base_feedback_enabled' => ['sometimes', 'boolean'],
            'widget_enabled' => ['sometimes', 'boolean'],
            'chat_enabled' => ['sometimes', 'required', 'boolean'],
            'two_factor_required' => ['sometimes', 'boolean'],
            'widget_color' => ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'widget_position' => ['sometimes', 'string', 'in:bottom-right,bottom-left'],
            'widget_greeting' => ['sometimes', 'nullable', 'string', 'max:255'],
            'widget_departments' => ['sometimes', 'nullable', 'string', 'max:1000', 'regex:/^[0-9,\s]*$/'],
            'widget_allowed_origins' => ['sometimes', 'nullable', 'string', 'max:5000', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
                    if (WidgetOrigins::normalizePattern($entry) === null) {
                        $fail(__('escalated::messages.settings.invalid_widget_origin', ['origin' => $entry]));
                    }
                }
            }],
        ];
    }

    public function update(Request $request)
    {
        try {
            return $this->save($request);
        } catch (ValidationException $e) {
            // Refused input is kept in the session to fill the form in again.
            // Secrets must not be.
            foreach (self::SENSITIVE_KEYS as $key) {
                $request->query->remove($key);
                $request->offsetUnset($key);
            }

            throw $e;
        }
    }

    protected function save(Request $request)
    {
        $validated = $request->validate($this->rules());

        // All or nothing: mail polling must never read a new IMAP server with
        // the password of the old one.
        Escalated::db()->transaction(function () use ($validated) {
            $this->lockSettings();

            if ($this->movesImapPassword($validated)) {
                throw ValidationException::withMessages(['imap_password' => 'Enter the IMAP password again to change its server.']);
            }

            foreach ($validated as $key => $value) {
                // Skip sensitive fields that still contain the masked placeholder
                if (in_array($key, self::SENSITIVE_KEYS, true) && $this->isMaskedValue($value)) {
                    continue;
                }

                if ($key === 'agent_replies_allowed_domains' || $key === 'agent_replies_trusted_authserv_ids') {
                    $value = implode(', ', InboundEmailSettings::parseDomains($value));
                }

                if (! EscalatedSettings::set($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value)) {
                    throw ValidationException::withMessages([$key => 'This setting could not be saved.']);
                }
            }
        });

        return redirect()->back()->with('success', __('escalated::messages.settings.updated'));
    }

    /**
     * Make other saves wait for this one, and read the settings as the last
     * one left them. Writing each row its own value locks the rows on MySQL
     * and PostgreSQL, and the database on SQLite, which ignores FOR UPDATE.
     */
    protected function lockSettings(): void
    {
        $query = EscalatedSettings::query()->toBase();
        $query->update(['value' => $query->raw($query->getGrammar()->wrap('value'))]);
        EscalatedSettings::flushCache();
    }

    /**
     * Whether the saved IMAP password would be sent to a different server, or
     * with different encryption, than it was saved for. An admin has to type
     * it again, since the page never shows it to them.
     */
    protected function movesImapPassword(array $validated): bool
    {
        $config = config('escalated.inbound_email.imap');
        $password = EscalatedSettings::get('imap_password', $config['password'] ?? '');
        $keepsPassword = ! array_key_exists('imap_password', $validated) || $this->isMaskedValue($validated['imap_password']);

        if (! $keepsPassword || (string) $password === '') {
            return false;
        }

        foreach (['host' => '', 'port' => 993, 'encryption' => 'ssl'] as $key => $default) {
            if (array_key_exists("imap_{$key}", $validated)
                && (string) $validated["imap_{$key}"] !== (string) EscalatedSettings::get("imap_{$key}", $config[$key] ?? $default)) {
                return true;
            }
        }

        return false;
    }

    protected function getSettings(): array
    {
        return [
            'guest_tickets_enabled' => EscalatedSettings::getBool('guest_tickets_enabled', true),
            'allow_customer_close' => EscalatedSettings::allowCustomerClose(),
            'auto_close_resolved_after_days' => EscalatedSettings::autoCloseResolvedAfterDays(),
            'max_attachments_per_reply' => EscalatedSettings::maxAttachmentsPerReply(),
            'max_attachment_size_kb' => EscalatedSettings::maxAttachmentSizeKb(),
            'ticket_reference_prefix' => EscalatedSettings::get('ticket_reference_prefix', 'ESC'),
            'show_powered_by' => EscalatedSettings::getBool('show_powered_by', true),
            'inbound_email_enabled' => EscalatedSettings::getBool('inbound_email_enabled', (bool) config('escalated.inbound_email.enabled', false)),
            'inbound_email_adapter' => EscalatedSettings::get('inbound_email_adapter', config('escalated.inbound_email.adapter', 'mailgun')),
            'inbound_email_address' => EscalatedSettings::get('inbound_email_address', config('escalated.inbound_email.address', '')),
            'mailgun_signing_key' => $this->maskSecret(EscalatedSettings::get('mailgun_signing_key', config('escalated.inbound_email.mailgun.signing_key', ''))),
            'postmark_inbound_token' => $this->maskSecret(EscalatedSettings::get('postmark_inbound_token', config('escalated.inbound_email.postmark.token', ''))),
            'ses_topic_arn' => EscalatedSettings::get('ses_topic_arn', config('escalated.inbound_email.ses.topic_arn', '')),
            'imap_host' => EscalatedSettings::get('imap_host', config('escalated.inbound_email.imap.host', '')),
            'imap_port' => EscalatedSettings::getInt('imap_port', (int) config('escalated.inbound_email.imap.port', 993)),
            'imap_encryption' => EscalatedSettings::get('imap_encryption', config('escalated.inbound_email.imap.encryption', 'ssl')),
            'imap_username' => EscalatedSettings::get('imap_username', config('escalated.inbound_email.imap.username', '')),
            'imap_password' => $this->maskSecret(EscalatedSettings::get('imap_password', config('escalated.inbound_email.imap.password', ''))),
            'imap_mailbox' => EscalatedSettings::get('imap_mailbox', config('escalated.inbound_email.imap.mailbox', 'INBOX')),
            'agent_replies_enabled' => InboundEmailSettings::agentRepliesEnabled(),
            'agent_replies_require_authentication' => InboundEmailSettings::agentRepliesRequireAuthentication(),
            'agent_replies_allowed_domains' => implode(', ', InboundEmailSettings::agentRepliesAllowedDomains()),
            'agent_replies_notify_on_rejection' => InboundEmailSettings::agentRepliesNotifyOnRejection(),
            'agent_replies_trusted_authserv_ids' => implode(', ', InboundEmailSettings::trustedAuthservIds()),
            'reopen_on_requester_reply' => InboundEmailSettings::reopenOnReply('requester'),
            'reopen_on_agent_reply' => InboundEmailSettings::reopenOnReply('agent'),
            'strip_quoted_requester_replies' => InboundEmailSettings::stripQuotedRequesterReplies(),
            'knowledge_base_enabled' => EscalatedSettings::getBool('knowledge_base_enabled', true),
            'knowledge_base_public' => EscalatedSettings::getBool('knowledge_base_public', true),
            'knowledge_base_feedback_enabled' => EscalatedSettings::getBool('knowledge_base_feedback_enabled', true),
            'widget_enabled' => EscalatedSettings::getBool('widget_enabled', false),
            'chat_enabled' => EscalatedSettings::getBool('chat_enabled', false),
            'two_factor_required' => EscalatedSettings::getBool('two_factor_required', (bool) config('escalated.two_factor.required', false)),
            'widget_color' => EscalatedSettings::get('widget_color', '#4F46E5'),
            'widget_position' => EscalatedSettings::get('widget_position', 'bottom-right'),
            'widget_greeting' => EscalatedSettings::get('widget_greeting', 'Hi there! How can we help?'),
            'widget_departments' => EscalatedSettings::get('widget_departments', ''),
            'widget_allowed_origins' => EscalatedSettings::get('widget_allowed_origins', ''),
        ];
    }

    /**
     * Check if a value looks like a masked placeholder (contains only * after optional prefix).
     */
    protected function isMaskedValue(?string $value): bool
    {
        return SecretMask::isMasked($value);
    }

    /**
     * Mask a secret value for display: shows whether it is set, and nothing
     * of the value itself.
     */
    protected function maskSecret(?string $value): string
    {
        return SecretMask::mask($value);
    }

    /**
     * Settings pages of their own, linked from the main settings page:
     * `{key, label, description, url}`.
     *
     * @return list<array{key: string, label: string, description: string, url: string}>
     */
    protected function settingPages(): array
    {
        $pages = [];

        if (Route::has('escalated.admin.settings.mcp')) {
            $pages[] = [
                'key' => 'mcp',
                'label' => 'MCP server',
                'description' => 'Let agents connect AI assistants such as Claude, Cursor or VS Code to work tickets as themselves.',
                'url' => route('escalated.admin.settings.mcp'),
            ];
        }

        return $pages;
    }
}

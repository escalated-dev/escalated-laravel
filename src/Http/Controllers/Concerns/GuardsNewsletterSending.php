<?php

namespace Escalated\Laravel\Http\Controllers\Concerns;

use Escalated\Laravel\Http\Middleware\CheckPermission;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Newsletter\NewsletterTemplate;
use Illuminate\Support\Facades\Auth;

/**
 * Send-class newsletter actions need newsletters.send (newsletters.manage is
 * enforced on the whole admin route group). A scheduled newsletter goes out
 * as it stands, so changing what it reads at send time counts as sending.
 */
trait GuardsNewsletterSending
{
    protected function requireSendPermission(): void
    {
        abort_unless(
            CheckPermission::allows(Auth::id(), 'newsletters.send'),
            403,
            'You do not have the required permission: newsletters.send'
        );
    }

    /** A scheduled newsletter's recipients are read from its list when it is due. */
    protected function authorizeListChange(NewsletterList $list): void
    {
        if (Newsletter::where('target_list_id', $list->getKey())->where('status', 'scheduled')->exists()) {
            $this->requireSendPermission();
        }
    }

    /** Without its own body or theme, a newsletter takes the template's for each delivery. */
    protected function authorizeTemplateChange(NewsletterTemplate $template): void
    {
        $used = Newsletter::where('template_id', $template->getKey())
            ->whereIn('status', ['scheduled', 'sending', 'paused'])
            ->where(fn ($query) => $query->whereNull('body_markdown')->orWhereNull('theme'))
            ->exists();

        if ($used) {
            $this->requireSendPermission();
        }
    }
}

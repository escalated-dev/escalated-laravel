<?php

namespace Escalated\Laravel\Http\Controllers\Concerns;

use Closure;
use Escalated\Laravel\Escalated;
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

    /** Tries of a transaction: deleting a template or list also locks its newsletters, which can deadlock with an edit. */
    private const ATTEMPTS = 3;

    /**
     * Change a list. A scheduled newsletter's recipients are read from its list
     * when it is due. The row lock keeps one from being scheduled in between
     * (see lockNewsletterSources). The change gets the list as read under the
     * lock, anew on each try.
     */
    protected function changeList(NewsletterList $list, Closure $change): mixed
    {
        return Escalated::db()->transaction(function () use ($list, $change) {
            $locked = NewsletterList::whereKey($list->getKey())->lockForUpdate()->firstOrFail();
            $this->authorizeListChange($locked);

            return $change($locked);
        }, self::ATTEMPTS);
    }

    /** The same for a template. */
    protected function changeTemplate(NewsletterTemplate $template, Closure $change): mixed
    {
        return Escalated::db()->transaction(function () use ($template, $change) {
            $locked = NewsletterTemplate::whereKey($template->getKey())->lockForUpdate()->firstOrFail();
            $this->authorizeTemplateChange($locked);

            return $change($locked);
        }, self::ATTEMPTS);
    }

    /** Inside the transaction that saves a newsletter: wait for changes to its list and template. */
    protected function lockNewsletterSources(mixed $listId, mixed $templateId): void
    {
        NewsletterList::whereKey($listId)->lockForUpdate()->first();
        if ($templateId) {
            NewsletterTemplate::whereKey($templateId)->lockForUpdate()->first();
        }
    }

    private function authorizeListChange(NewsletterList $list): void
    {
        if (Newsletter::where('target_list_id', $list->getKey())->where('status', 'scheduled')->exists()) {
            $this->requireSendPermission();
        }
    }

    /** Without its own body or theme, a newsletter takes the template's for each delivery. */
    private function authorizeTemplateChange(NewsletterTemplate $template): void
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

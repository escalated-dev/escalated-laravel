<?php

namespace Escalated\Laravel\Console\Commands;

use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Newsletter\Newsletter;
use Escalated\Laravel\Services\Newsletter\NewsletterDispatcherService;
use Escalated\Laravel\Services\Newsletter\NewsletterPlannerService;
use Illuminate\Console\Command;

class DispatchNewslettersCommand extends Command
{
    protected $signature = 'escalated:newsletters:dispatch';

    protected $description = 'Plan scheduled newsletters whose time has come and dispatch a batch of pending deliveries.';

    public function handle(NewsletterPlannerService $planner, NewsletterDispatcherService $dispatcher): int
    {
        if (! config('escalated.enable_newsletters', false)) {
            $this->info('Newsletter feature disabled — skipping.');

            return self::SUCCESS;
        }

        $due = Newsletter::where('status', 'scheduled')
            ->where('scheduled_at', '<=', now());

        $failed = false;
        foreach ((clone $due)->get() as $newsletter) {
            try {
                // One transaction: a newsletter seen as sending without its
                // deliveries would be marked as sent.
                Escalated::db()->transaction(function () use ($due, $newsletter, $planner) {
                    // It may have been edited since it was selected.
                    if ((clone $due)->whereKey($newsletter->id)->update(['status' => 'sending']) !== 1) {
                        return;
                    }
                    $newsletter->refresh();
                    $this->info("Planning newsletter #{$newsletter->id}");
                    $planner->plan($newsletter);
                });
            } catch (\Throwable $e) {
                // It stays scheduled for the next run, and the others still go out.
                report($e);
                $this->error("Newsletter #{$newsletter->id} could not be planned: {$e->getMessage()}");
                $failed = true;
            }
        }

        $this->info('Dispatching batch…');
        $dispatcher->dispatchBatch();
        $this->info('Done.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

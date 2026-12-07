<?php

namespace Escalated\Laravel\Console\Commands;

use Escalated\Laravel\Models\DelayedAction;
use Escalated\Laravel\Services\WorkflowEngine;
use Illuminate\Console\Command;

class ProcessDelayedActionsCommand extends Command
{
    protected $signature = 'escalated:process-delayed-actions';

    protected $description = 'Process due delayed workflow actions';

    public function handle(WorkflowEngine $engine): int
    {
        $dueActions = DelayedAction::due()
            ->with(['workflow', 'ticket'])
            ->get();

        $processed = 0;

        foreach ($dueActions as $delayedAction) {
            if (! $this->claim($delayedAction)) {
                continue;
            }

            // A deactivated workflow's remaining steps do not run.
            if (! $delayedAction->workflow || ! $delayedAction->ticket || ! $delayedAction->workflow->is_active) {
                $this->cancel($delayedAction);

                continue;
            }

            // Re-evaluate conditions before executing
            $matched = $engine->evaluateConditions(
                $delayedAction->workflow->conditions ?? [],
                $delayedAction->ticket
            );

            if (! $matched) {
                $this->cancel($delayedAction);

                continue;
            }

            try {
                // Execute remaining actions (which may include further delays)
                $engine->executeActions(
                    $delayedAction->workflow,
                    $delayedAction->ticket,
                    $delayedAction->remaining_actions ?? []
                );

                $processed++;
            } catch (\Throwable $e) {
                $this->error("Failed to process delayed action {$delayedAction->id}: {$e->getMessage()}");
                $this->cancel($delayedAction);
            }
        }

        $this->info("Processed {$processed} delayed actions.");

        return self::SUCCESS;
    }

    /**
     * Mark the row executed before acting on it. Only one run can do that, so
     * a run that overlaps this one (a slow webhook, a second server) skips it.
     */
    protected function claim(DelayedAction $delayedAction): bool
    {
        $claimed = DelayedAction::query()->whereKey($delayedAction->getKey())
            ->pending()
            ->update(['executed' => true]) === 1;

        if ($claimed) {
            $delayedAction->forceFill(['executed' => true])->syncOriginalAttribute('executed');
        }

        return $claimed;
    }

    protected function cancel(DelayedAction $delayedAction): void
    {
        $delayedAction->update(['executed' => false, 'cancelled' => true]);
    }
}

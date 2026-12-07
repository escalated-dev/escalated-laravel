<?php

use Escalated\Laravel\Models\DelayedAction;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Models\Workflow;
use Illuminate\Support\Facades\Artisan;

/**
 * escalated:process-delayed-actions runs the steps a workflow left after a
 * `delay`, every minute.
 */
function delayedStep(array $workflowAttributes = []): DelayedAction
{
    $workflow = Workflow::create([
        'name' => 'Follow up',
        'trigger_event' => 'ticket.created',
        'conditions' => [],
        'actions' => [],
        'is_active' => true,
        'position' => 0,
        ...$workflowAttributes,
    ]);

    return DelayedAction::create([
        'workflow_id' => $workflow->id,
        'ticket_id' => Ticket::factory()->create()->id,
        'action' => ['type' => 'delay', 'value' => 60],
        'remaining_actions' => [['type' => 'add_note', 'value' => 'Checked in']],
        'execute_at' => now()->subMinute(),
    ]);
}

it('runs the remaining steps once they are due', function () {
    $step = delayedStep();

    $this->artisan('escalated:process-delayed-actions')->assertSuccessful();

    expect(Reply::where('ticket_id', $step->ticket_id)->where('body', 'Checked in')->count())->toBe(1)
        ->and($step->fresh()->executed)->toBeTrue()
        ->and($step->fresh()->cancelled)->toBeFalse();
});

it('runs a step once when a second run starts while the first is still acting', function () {
    $step = delayedStep();

    // A slow step (a webhook, say) lets the next minute's run start before
    // this one finishes.
    $overlapped = false;
    Reply::creating(function () use (&$overlapped) {
        if (! $overlapped) {
            $overlapped = true;
            Artisan::call('escalated:process-delayed-actions');
        }
    });

    $this->artisan('escalated:process-delayed-actions')->assertSuccessful();

    expect(Reply::where('ticket_id', $step->ticket_id)->where('body', 'Checked in')->count())->toBe(1)
        ->and($step->fresh()->executed)->toBeTrue();
});

it('cancels the pending steps of a workflow that has been deactivated', function () {
    $step = delayedStep(['is_active' => false]);

    $this->artisan('escalated:process-delayed-actions')->assertSuccessful();

    expect(Reply::where('ticket_id', $step->ticket_id)->count())->toBe(0)
        ->and($step->fresh()->cancelled)->toBeTrue()
        ->and($step->fresh()->executed)->toBeFalse();
});

it('cancels a step whose actions fail', function () {
    $step = delayedStep();
    Reply::creating(fn () => throw new RuntimeException('Database unavailable'));

    $this->artisan('escalated:process-delayed-actions')->assertSuccessful();

    expect($step->fresh()->cancelled)->toBeTrue()
        ->and($step->fresh()->executed)->toBeFalse();
});

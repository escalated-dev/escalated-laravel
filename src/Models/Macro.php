<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Macro extends Model
{
    use UsesEscalatedConnection;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'actions' => 'array',
            'is_shared' => 'boolean',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('macros');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Escalated::userModel(), 'created_by');
    }

    /**
     * The actions in the order they run: as written, except that an assignment
     * waits for the last department change, so nobody is assigned the ticket
     * in a department they were not checked against.
     */
    public function orderedActions(): array
    {
        $actions = array_values($this->actions);
        $types = array_map(fn ($action) => $action['type'] ?? null, $actions);
        $moved = array_keys($types, 'department', true);
        $end = $moved === [] ? 0 : end($moved) + 1;
        [$assignments, $others] = collect(array_slice($actions, 0, $end))
            ->partition(fn ($action) => ($action['type'] ?? null) === 'assign');

        return [...$others->values(), ...$assignments->values(), ...array_slice($actions, $end)];
    }

    public function scopeShared($query)
    {
        return $query->where('is_shared', true);
    }

    public function scopeForAgent($query, int|string $agentId)
    {
        return $query->where(function ($q) use ($agentId) {
            $q->where('is_shared', true)
                ->orWhere('created_by', $agentId);
        });
    }
}

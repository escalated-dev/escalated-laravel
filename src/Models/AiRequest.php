<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One AI assist request, for the admin usage table (docs/ai-assist.md).
 * `prompt` and `response` are filled only while `ai_log_content` is on, and
 * are stored encrypted.
 */
class AiRequest extends Model
{
    use UsesEscalatedConnection;

    public const STATUS_SUCCESS = 'success';

    public const STATUS_ERROR = 'error';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['prompt', 'response'];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'duration_ms' => 'integer',
            'prompt' => 'encrypted',
            'response' => 'encrypted',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('ai_requests');
    }

    public function aiConnection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class, 'ai_connection_id');
    }
}

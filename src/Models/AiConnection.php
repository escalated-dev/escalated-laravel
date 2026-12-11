<?php

namespace Escalated\Laravel\Models;

use Escalated\Laravel\Concerns\UsesEscalatedConnection;
use Escalated\Laravel\Escalated;
use Illuminate\Database\Eloquent\Model;

/**
 * An AI assist provider connection (docs/ai-assist.md).
 *
 * `api_key` is encrypted with the application key and hidden from
 * serialization; the admin page learns only whether one is set.
 *
 * @property string $name
 * @property string $driver openai_compatible|anthropic
 * @property string $base_url
 * @property string|null $api_key
 * @property string $model
 * @property bool $is_active
 */
class AiConnection extends Model
{
    use UsesEscalatedConnection;

    public const DRIVER_OPENAI_COMPATIBLE = 'openai_compatible';

    public const DRIVER_ANTHROPIC = 'anthropic';

    public const DRIVERS = [self::DRIVER_OPENAI_COMPATIBLE, self::DRIVER_ANTHROPIC];

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function getTable(): string
    {
        return Escalated::table('ai_connections');
    }

    public function hasApiKey(): bool
    {
        return $this->getRawOriginal('api_key') !== null && $this->getRawOriginal('api_key') !== '';
    }

    /**
     * The shape the admin page receives. Never includes the key.
     *
     * @return array{id: int, name: string, driver: string, base_url: string, model: string, is_active: bool, api_key_set: bool}
     */
    public function toAdminArray(): array
    {
        return [
            'id' => (int) $this->getKey(),
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => $this->base_url,
            'model' => $this->model,
            'is_active' => (bool) $this->is_active,
            'api_key_set' => $this->hasApiKey(),
        ];
    }
}

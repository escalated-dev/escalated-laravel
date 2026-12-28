<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalatedSettings;
use Illuminate\Validation\Rule;

/**
 * The departments a customer or guest may choose. Every requester form
 * offers active departments; the widget offers those named in the
 * `widget_departments` setting, or every active one while it is empty.
 * Staff ticket creation does not use this.
 */
final class RequesterDepartments
{
    /** @return list<mixed> Validation rules for a requester's department_id. */
    public static function rules(bool $widget = false): array
    {
        return ['nullable', 'integer', Rule::exists(Department::class, 'id')
            ->where(fn ($query) => self::constrain($query, $widget))];
    }

    /**
     * @template T
     *
     * @param  T  $query
     * @return T
     */
    public static function constrain(mixed $query, bool $widget = false): mixed
    {
        $query->where('is_active', true);

        $ids = $widget
            ? array_filter(array_map('intval', explode(',', (string) EscalatedSettings::get('widget_departments', ''))))
            : [];

        return $ids === [] ? $query : $query->whereIn('id', $ids);
    }
}

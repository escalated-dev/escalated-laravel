<?php

namespace Escalated\Laravel\Support;

use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use SplObjectStorage;

/**
 * Limits the host's user records in page data to the fields the screens show
 * (`escalated.page_user_fields`). A user model serializes every column it does
 * not hide, and the host's table may hold far more than a ticket page needs.
 *
 * Works on copies: the models passed in keep all their fields.
 */
final class PageUsers
{
    /** @var SplObjectStorage<Model, Model> Copies by their original, which also ends cycles. */
    private SplObjectStorage $copies;

    /** @param  list<string>  $fields */
    private function __construct(private readonly string $userModel, private readonly array $fields)
    {
        // Not by object ID: PHP gives the ID of a freed original to another model.
        $this->copies = new SplObjectStorage;
    }

    public static function limit(mixed $data): mixed
    {
        $fields = [
            (string) config('escalated.user_display_column', 'name'),
            ...(array) config('escalated.page_user_fields', ['name', 'email', 'avatar', 'is_online']),
        ];

        return (new self(Escalated::userModel(), array_values(array_unique($fields))))->walk($data);
    }

    private function walk(mixed $data): mixed
    {
        return match (true) {
            is_array($data) => array_map($this->walk(...), $data),
            $data instanceof Model => $this->model($data),
            $data instanceof Collection => $data->map($this->walk(...)),
            $data instanceof AbstractPaginator, $data instanceof AbstractCursorPaginator => (clone $data)
                ->setCollection($data->getCollection()->map($this->walk(...))),
            default => $data,
        };
    }

    /** @return list<string> */
    private function visible(Model $user): array
    {
        $fields = [$user->getKeyName(), ...$this->fields];
        if ($user->getVisible() === []) {
            return $fields;
        }

        // The host's model lists what it shows. An empty list would show all.
        return array_values(array_intersect($fields, $user->getVisible())) ?: [''];
    }

    /** The name of the `organization` or `company` the host's model serializes, if any. */
    private function organization(Model $user): ?string
    {
        foreach (['organization', 'company'] as $key) {
            $value = $this->serialized($user, $key);
            $name = match (true) {
                is_string($value) => $value,
                $value instanceof Model => $this->serialized($value, 'name'),
                default => data_get($value, 'name'),
            };
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return null;
    }

    /** A value the model serializes, or null when it hides it or does not have it loaded. */
    private function serialized(Model $model, string $key): mixed
    {
        $shown = ! in_array($key, $model->getHidden(), true)
            && ($model->getVisible() === [] || in_array($key, $model->getVisible(), true))
            && (array_key_exists($key, $model->getAttributes()) || $model->relationLoaded($key) || $model->hasAppended($key));

        return $shown ? $model->getAttribute($key) : null;
    }

    private function model(Model $model): Model
    {
        if (isset($this->copies[$model])) {
            return $this->copies[$model];
        }

        $copy = $this->copies[$model] = clone $model;
        // A ticket's requester may be another of the host's models.
        if ($model instanceof $this->userModel || $model instanceof Ticketable) {
            return $copy->setVisible($this->visible($model));
        }

        // Serializing a ticket reads these, which loads the users behind them.
        // Read now, those are limited too.
        if ($copy instanceof Ticket && $copy->hasAppended('requester_name')) {
            $copy->requester_name;
            $copy->last_reply_author;
        }

        // The ticket page shows the requester's organization, by name only.
        $requester = $copy instanceof Ticket && $copy->relationLoaded('requester') ? $copy->getRelation('requester') : null;
        if ($requester instanceof Model && ! isset($copy->organization) && ($name = $this->organization($requester)) !== null) {
            $copy->setAttribute('organization', $name);
        }

        foreach ($copy->getRelations() as $name => $related) {
            $copy->setRelation($name, $this->walk($related));
        }

        return $copy;
    }
}

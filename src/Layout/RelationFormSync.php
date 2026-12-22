<?php

declare(strict_types=1);

namespace Noerd\Layout;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use LogicException;
use Noerd\Data\RelationFormDefinition;
use Noerd\Resources\ResourceRegistry;

/**
 * Hydrates, strips and persists the relation forms a resource declares.
 *
 * @internal
 */
final class RelationFormSync
{
    /**
     * @return array<string, RelationFormDefinition> form key => definition
     */
    public static function forms(string $modelClass): array
    {
        $forms = [];
        foreach (app(ResourceRegistry::class)->claimsOf($modelClass) as $resource) {
            $forms += $resource->relationForms();
        }

        return $forms;
    }

    /**
     * Persist one form onto its owner, unless it carries no data.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $fields
     */
    public static function persist(Model $owner, RelationFormDefinition $definition, array $data, ?array $fields = null): bool
    {
        $data = array_intersect_key($data, array_flip($fields ?? $definition->fields));

        if (! self::hasFormData($definition, $data, $fields)) {
            return false;
        }

        if ($definition->persistUsing) {
            ($definition->persistUsing)($owner, $data);

            return true;
        }

        self::defaultPersist($owner, $definition, $data);

        return true;
    }

    /**
     * Whether the form carries data worth persisting; it is validated exactly then.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $fields
     */
    public static function hasFormData(RelationFormDefinition $definition, array $data, ?array $fields = null): bool
    {
        $data = array_intersect_key($data, array_flip($fields ?? $definition->fields));

        if ($definition->persistWhen) {
            return (bool) ($definition->persistWhen)($data);
        }

        foreach ($data as $value) {
            if (is_string($value) ? mb_trim($value) !== '' : $value !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function defaultPersist(Model $owner, RelationFormDefinition $definition, array $data): void
    {
        $data = array_map(
            fn(mixed $value): mixed => is_string($value) && mb_trim($value) === '' ? null : $value,
            $data,
        );

        $relation = $owner->{$definition->relation}();

        if ($relation instanceof BelongsTo) {
            $related = $owner->{$definition->relation};

            if ($related) {
                $related->update($data);
            } else {
                $related = $relation->getRelated()->newQuery()->create($data);
                $relation->associate($related);
                $owner->save();
            }

            return;
        }

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            $relation->updateOrCreate([], $data);

            return;
        }

        throw new LogicException(sprintf(
            'Relation form [%s] on [%s] uses an unsupported relation type [%s] — declare a persistUsing closure.',
            $definition->relation,
            $owner::class,
            $relation::class,
        ));
    }
}

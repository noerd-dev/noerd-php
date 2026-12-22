<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Database\Eloquent\Model;
use Noerd\Contracts\Linter;
use Noerd\Resources\ResourceRegistry;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Lints that the model of a resource guards attributes instead of listing fillable ones.
 *
 * @internal
 */
final class GuardedModelLinter implements Linter
{
    public function __construct(private readonly ResourceRegistry $registry) {}

    public function lint(): array
    {
        $issues = [];

        foreach ($this->registry->all() as $resource) {
            $class = $resource->modelClass();

            if (isset($issues[$class]) || ! $resource->ownsModel() || ! $resource->definition()->derivesFields() || ! $resource->definition()->writes()) {
                continue;
            }

            try {
                $model = new $class();
            } catch (Throwable) {
                continue;
            }

            if ((new ReflectionProperty(Model::class, 'guarded'))->getValue($model) !== ['*']) {
                continue;
            }

            $issues[$class] = [
                'file' => (string) (new ReflectionClass($class))->getFileName(),
                'location' => $model->getFillable() === [] ? '$guarded' : '$fillable',
                'severity' => ConfigLinter::ERROR,
                'message' => sprintf(
                    'The model [%s] of the resource [%s] guards every attribute (%s), so no channel writes a field. Declare `protected $guarded = [];` or only the sensitive attributes instead.',
                    $class,
                    $resource->key(),
                    $model->getFillable() === [] ? '$guarded = [\'*\']' : 'it lists $fillable',
                ),
            ];
        }

        return array_values($issues);
    }
}

<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Illuminate\Support\Str;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceRegistry;

/**
 * What the generators of actions, dialogs and lookups share.
 */
trait GeneratesStepFiles
{
    use GeneratesResourceFiles;

    /**
     * @return class-string<Resource>|null
     */
    protected function resourceClass(): ?string
    {
        $key = (string) $this->option('resource');
        $registry = app(ResourceRegistry::class);

        if ($key === '' || ! $registry->has($key)) {
            $this->error("No resource [{$key}] exists — name one with --resource=.");

            return null;
        }

        return $registry->get($key)::class;
    }

    /**
     * Write the class of a step and answer it.
     *
     * @param  class-string  $base
     * @param  class-string<Resource>|null  $resource
     * @return array{class: string, short: string, path: string, replacements: array<string, string>}
     */
    protected function writeStep(string $folder, string $stub, string $base, ?string $resource): array
    {
        $model = $resource === null || $this->option('without-record') ? null : $resource::model();
        $target = $this->classTarget($folder, (string) $this->argument('name'), array_values(array_filter([$base, $resource, $model])));

        $record = $model === null ? '' : class_basename($model) . ' $' . Str::camel(class_basename($model));

        $this->writeStubs([$target['path'] => $stub], [
            ...$target['replacements'],
            '{{ResourceShort}}' => $resource === null ? '' : class_basename($resource),
            '{{record}}' => $record,
            '{{record, }}' => $record === '' ? '' : "{$record}, ",
            '{{Description}}' => Str::ucfirst(mb_strtolower(Str::headline($target['short']))) . '.',
        ]);

        return $target;
    }
}

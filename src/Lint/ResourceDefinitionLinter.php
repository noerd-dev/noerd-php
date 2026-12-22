<?php

declare(strict_types=1);

namespace Noerd\Lint;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Noerd\Helpers\ComponentNaming;
use Noerd\Helpers\SecretNames;
use Noerd\Resources\Definition\ResourceDefinition;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Definition\TableFields;
use Noerd\Services\PicklistRegistryService;
use Throwable;

/**
 * Checks the contracts of the resources for `noerd:lint`.
 *
 * @internal
 */
final class ResourceDefinitionLinter
{
    public function __construct(
        private readonly ResourceDirectory $directory,
        private readonly PicklistRegistryService $picklistRegistryService,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        try {
            $contracts = $this->directory->contracts();
        } catch (InvalidArgumentException $exception) {
            return [$this->issue('', 'key', ConfigLinter::ERROR, $exception->getMessage())];
        }

        $definitions = [];
        $issues = [];

        foreach ($contracts as $key => $contract) {
            try {
                $definitions[$key] = ResourceDirectory::definitionOf($contract);
            } catch (Throwable $exception) {
                $issues[] = $this->issue($contract['file'], 'contract', ConfigLinter::ERROR, $exception->getMessage());
            }
        }

        foreach ($definitions as $definition) {
            $issues = [...$issues, ...$this->lintDefinition($definition, array_keys($contracts)), ...$this->lintScreenApp($definition)];
        }

        return $issues;
    }

    /**
     * How many fields fall back to Laravel rules (`rules:`).
     */
    public function rulesEscapes(): int
    {
        $count = 0;

        foreach ($this->safeDefinitions() as $definition) {
            foreach ($this->specs($definition) as $spec) {
                $count += isset($spec['rules']) ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function lintDefinition(ResourceDefinition $definition, array $keys): array
    {
        $issues = [];
        $resource = $definition->resource;

        // A redundant read-only flag hides the few that carry a rule of the domain.
        $flagged = [
            ...array_map(fn(string $name): string => "fields.{$name}", array_keys(array_filter($definition->fields ?? [], fn(array $spec): bool => ($spec['readOnly'] ?? false) === true))),
            ...array_map(
                fn(string $name): string => "readOnly.{$name}",
                // A secret-looking column listed there is readable on purpose.
                array_filter($definition->readOnly, fn(string $name): bool => ! SecretNames::matches($name)),
            ),
        ];

        foreach ($flagged as $location) {
            $name = explode('.', $location, 2)[1];

            if ($definition->isWrittenByNoChannel($name)) {
                $issues[] = $this->issue($definition->file, $location, ConfigLinter::WARNING, $definition->writes()
                    ? sprintf('[%s] is a timestamp of the model and read-only by itself: remove the flag.', $name)
                    : sprintf('The resource offers neither create nor update, so [%s] is read-only by itself: remove the flag.', $name));
            }
        }

        foreach ($this->specs($definition) as $path => $spec) {
            if (($spec['type'] ?? null) === 'reference' && ! in_array($spec['resource'] ?? null, $keys, true)) {
                $issues[] = $this->issue($definition->file, $path, ConfigLinter::ERROR, sprintf('The reference names the resource [%s], which does not exist.', $spec['resource'] ?? ''));
            }

            if (isset($spec['options']) && ! $this->picklistRegistryService->has((string) $spec['options'])) {
                $issues[] = $this->issue($definition->file, $path, ConfigLinter::ERROR, sprintf('No picklist [%s] is registered (PicklistRegistryService).', $spec['options']));
            }

            if (($spec['type'] ?? null) === 'enum' && ! str_contains($path, '.') && ($cases = $this->enumCases($definition->model, $path)) !== null) {
                $values = $spec['values'] ?? [];

                if (array_diff($values, $cases) !== [] || array_diff($cases, $values) !== []) {
                    $issues[] = $this->issue($definition->file, $path, ConfigLinter::WARNING, sprintf('The values (%s) differ from the enum cast of the model (%s).', implode(', ', $values), implode(', ', $cases)));
                }
            }
        }

        // `internal` may name a column only some installations have.
        if ($definition->derivesFields() && ($columns = TableFields::columnNames($definition)) !== []) {
            foreach (['readOnly', 'createOnly', 'writeOnly', 'filterable'] as $list) {
                foreach (array_diff($definition->{$list}, $columns) as $name) {
                    $issues[] = $this->issue($definition->file, "{$list}.{$name}", ConfigLinter::ERROR, sprintf('The table of %s has no column [%s].', $definition->model, $name));
                }
            }

            $hidden = class_exists($definition->model) ? (new $definition->model())->getHidden() : [];
            $decided = [...$definition->internal, ...$definition->readOnly, ...$definition->writeOnly, ...$hidden];

            foreach ($columns as $name) {
                if (SecretNames::matches($name) && ! in_array($name, $decided, true)) {
                    $issues[] = $this->issue($definition->file, 'writeOnly', ConfigLinter::ERROR, sprintf(
                        'The column [%s] looks like a secret, so every channel writes it and none reads it. Say so: list it under `writeOnly`, under `internal` (no field at all) or under `readOnly` (readable).',
                        $name,
                    ));
                }
            }
        }

        return $issues;
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function lintScreenApp(ResourceDefinition $definition): array
    {
        $resource = app($definition->resource);
        $component = $resource->listYaml() ?? $resource->detailYaml();

        if ($component !== null && ComponentNaming::ownerApp($component) !== null) {
            return [];
        }

        return [$this->issue($definition->file, 'screens', ConfigLinter::ERROR, sprintf(
            'The resource [%s] names its screens without their app, so no YAML is found: write `{app}::%s`.',
            $definition->key,
            $component ?? '{entities}-list',
        ))];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function specs(ResourceDefinition $definition): array
    {
        $specs = [];
        $collect = function (array $fields, string $prefix) use (&$collect, &$specs): void {
            foreach ($fields as $name => $spec) {
                $path = $prefix . $name;
                $specs[$path] = $spec;
                $collect(is_array($spec['fields'] ?? null) ? $spec['fields'] : [], $path . '.');
            }
        };

        $collect($definition->fields ?? [], '');
        $collect($definition->identifier ?? [], 'identifier.');
        $collect($definition->filters, 'filters.');

        return $specs;
    }

    /**
     * @param  class-string<Model>  $model
     * @return list<string>|null
     */
    private function enumCases(string $model, string $attribute): ?array
    {
        try {
            $cast = (new $model())->getCasts()[$attribute] ?? null;
        } catch (Throwable) {
            return null;
        }

        if (! is_string($cast) || ! is_subclass_of($cast, BackedEnum::class)) {
            return null;
        }

        return array_map(fn(BackedEnum $case): string => (string) $case->value, $cast::cases());
    }

    /**
     * @return list<ResourceDefinition>
     */
    private function safeDefinitions(): array
    {
        $definitions = [];

        try {
            foreach ($this->directory->contracts() as $contract) {
                try {
                    $definitions[] = ResourceDirectory::definitionOf($contract);
                } catch (Throwable) {
                }
            }
        } catch (InvalidArgumentException) {
        }

        return $definitions;
    }

    /**
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function issue(string $file, string $location, string $severity, string $message): array
    {
        return ['file' => $file, 'location' => $location, 'severity' => $severity, 'message' => $message];
    }
}

<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceRegistry;
use Noerd\Traits\BelongsToTenant;
use Noerd\Traits\NoerdModel;
use ReflectionClass;
use Throwable;

/**
 * Lints that every record names its tenant, also in a project with one tenant.
 *
 * @internal
 */
final class TenantLinter
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly ResourceDirectory $directory,
    ) {}

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(): array
    {
        $issues = [];
        $models = $this->directory->siblingClasses('Models', Model::class);

        foreach ($this->registry->all() as $resource) {
            $models[] = $resource->modelClass();
            $reason = $resource->missingTenantScope();

            if ($reason !== null) {
                $issues[$resource->modelClass()] ??= $this->issue($resource::class, $reason);
            }
        }

        foreach (array_unique($models) as $model) {
            $reason = isset($issues[$model]) ? null : $this->modelProblem($model);

            if ($reason !== null) {
                $issues[$model] = $this->issue($model, $reason);
            }
        }

        return array_values($issues);
    }

    /**
     * @param  class-string<Model>  $class
     */
    private function modelProblem(string $class): ?string
    {
        try {
            $model = new $class();
            $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
        } catch (Throwable) {
            return null;
        }

        if ($columns === []) {
            return null;
        }

        $named = in_array('tenant_id', $columns, true);
        $scoped = in_array(BelongsToTenant::class, class_uses_recursive($class), true);

        return match (true) {
            $named && ! $scoped => sprintf('The table [%s] has a tenant_id, but the model lacks the trait [%s]: its queries read the records of every tenant.', $model->getTable(), NoerdModel::class),
            $scoped && ! $named => sprintf('The model belongs to a tenant (NoerdModel), but its table [%s] has no column tenant_id. Add it and fill it for the existing rows.', $model->getTable()),
            default => null,
        };
    }

    /**
     * @param  class-string  $class
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function issue(string $class, string $message): array
    {
        return [
            'file' => (string) (new ReflectionClass($class))->getFileName(),
            'location' => 'tenant_id',
            'severity' => ConfigLinter::ERROR,
            'message' => $message,
        ];
    }
}

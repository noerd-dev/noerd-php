<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Noerd\Commands\Concerns\GeneratesResourceFiles;
use Noerd\Traits\BelongsToTenant;
use Noerd\Traits\NoerdModel;

final class MakeResourceCommand extends Command
{
    use GeneratesResourceFiles;

    protected $signature = 'noerd:make-resource
        {model : The model class name (e.g. Customer or App\\Models\\Customer)}
        {--app= : App the resource belongs to (e.g. sales)}';

    protected $description = 'Generate the resource class, the pages and routes of its list and form and their YAML from an existing Eloquent model';

    public function handle(): int
    {
        $result = $this->initializeFromModel($this->argument('model'));
        if ($result !== self::SUCCESS) {
            return $result;
        }

        $result = $this->selectApp($this->option('app'));
        if ($result !== self::SUCCESS) {
            return $result;
        }

        $result = $this->readColumns();
        if ($result !== self::SUCCESS) {
            return $result;
        }

        return $this->generate(function (): void {
            $this->generateResource();
            $this->newLine();
            $this->reportMissingTenant();
        });
    }

    /**
     * Write the whole resource; an existing file is kept unless the person confirms overwriting it.
     */
    private function generateResource(): void
    {
        $this->createResourceDefinition();

        $this->createResourcePages();
        $this->addResourceRoutes();

        $this->createListYaml();
        $this->createDetailYaml();

        $this->addResourceNavigation();
    }

    /**
     * A model without a tenant is refused by its resource, so tell the person what to add.
     */
    private function reportMissingTenant(): void
    {
        $missing = array_filter([
            in_array(BelongsToTenant::class, class_uses_recursive($this->modelClass), true)
                ? null
                : "the model {$this->modelClass} needs `use \\" . NoerdModel::class . ';`',
            Schema::hasColumn($this->tableName, 'tenant_id')
                ? null
                : "the table {$this->tableName} needs the column `\$table->foreignId('tenant_id')->constrained('noerd_tenants')`, filled for the existing rows",
        ]);

        if ($missing !== []) {
            $this->warn('Every record names its tenant — before the pages open, ' . implode(' and ', $missing) . '.');
        }
    }
}

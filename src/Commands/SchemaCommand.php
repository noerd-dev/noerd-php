<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Lint\ConfigLinter;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\YamlSchemaService;

final class SchemaCommand extends Command
{
    protected $signature = 'noerd:schema {--path= : Folder the files are written to (default: .schema in the app-configs folder)}';

    protected $description = 'Write the JSON Schema of every kind of app-configs YAML, with the types, picklists and features of this installation, for an editor';

    public function handle(
        Filesystem $filesystem,
        YamlSchemaService $yamlSchemaService,
        FieldTypeRegistryService $fieldTypeRegistryService,
        RelationFieldRegistryService $relationFieldRegistryService,
        PicklistRegistryService $picklistRegistryService,
        FeatureRegistryService $featureRegistryService,
    ): int {
        $path = (string) $this->option('path');
        $folder = match (true) {
            $path === '' => AppConfigsPath::absolute('.schema'),
            str_starts_with($path, '/') => $path,
            default => base_path($path),
        };
        $filesystem->ensureDirectoryExists($folder);

        $types = [...ConfigLinter::PLAIN_TYPES, ...array_keys($fieldTypeRegistryService->all()), ...array_keys($relationFieldRegistryService->all())];
        $suggestions = [
            'type' => array_values(array_unique($types)),
            'picklist' => $picklistRegistryService->names(),
            'showIfFeature' => $featureRegistryService->names(),
        ];

        foreach ($yamlSchemaService->kinds() as $kind) {
            $schema = $yamlSchemaService->schema($kind);
            $schema['$defs'] = self::suggested($schema['$defs'], $suggestions);
            $filesystem->put("{$folder}/{$kind}.json", json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        $this->components->info(sprintf('Wrote %d schemas to [%s].', count($yamlSchemaService->kinds()), $folder));

        return self::SUCCESS;
    }

    /**
     * Offer the registered names wherever a text of that key is taken.
     *
     * @param  array<int|string, mixed>  $node
     * @param  array<string, list<string>>  $suggestions
     * @return array<int|string, mixed>
     */
    private static function suggested(array $node, array $suggestions): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $node[$key] = isset($suggestions[$key]) && ($value['type'] ?? null) === 'string'
                ? [...$value, 'examples' => $suggestions[$key]]
                : self::suggested($value, $suggestions);
        }

        return $node;
    }
}

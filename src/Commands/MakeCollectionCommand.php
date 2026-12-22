<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use Noerd\Helpers\AppConfigsPath;
use Noerd\Services\SetupCollectionService;
use Symfony\Component\Yaml\Yaml;

final class MakeCollectionCommand extends Command
{
    protected $signature = 'noerd:make-collection
                            {name? : The collection name (snake_case, e.g. "expense_categories")}';

    protected $description = 'Create a new collection YAML file interactively';

    public function handle(): int
    {
        // A field-by-field wizard has no scripted form: it needs a terminal.
        if (! $this->input->isInteractive()) {
            $this->error('noerd:make-collection is an interactive wizard and cannot run with --no-interaction. Create the YAML file by hand.');

            return self::FAILURE;
        }

        $this->info('Creating a new collection...');

        $this->newLine();

        $name = $this->argument('name');

        if (is_string($name) && $name !== '') {
            $error = $this->validateName($name);

            if ($error !== null) {
                $this->error($error);

                return self::FAILURE;
            }
        } else {
            $name = text(
                label: 'Collection name (snake_case: the file name, its key in capitals)',
                placeholder: 'expense_categories',
                required: true,
                validate: fn(string $value) => $this->validateName($value),
            );
        }

        $title = text(
            label: 'Title (singular)',
            placeholder: 'Customer',
            required: true,
        );

        $listTitle = text(
            label: 'List title (plural)',
            placeholder: 'Customers',
            default: $title,
            required: true,
        );

        $key = mb_strtoupper($name);

        $description = text(
            label: 'Description (optional)',
            placeholder: '',
            default: '',
        );

        $fields = [];
        $this->newLine();
        $this->info('Now add fields to the collection:');

        do {
            $field = $this->askForField(count($fields) + 1);
            $fields[] = $field;
            $this->line("  Added field: {$field['field']}");

            $addMore = confirm(
                label: 'Add another field?',
                default: count($fields) < 3,
            );
        } while ($addMore);

        $collection = [
            'key' => $key,
            'title' => $title,
            'listTitle' => $listTitle,
            'description' => $description,
            'fields' => $fields,
        ];

        $targetFile = AppConfigsPath::setupCollections() . "/{$name}.yml";

        if (File::exists($targetFile)) {
            if (! confirm("File {$name}.yml already exists. Overwrite?", false)) {
                $this->warn('Aborted.');

                return self::FAILURE;
            }
        }

        File::ensureDirectoryExists(dirname($targetFile));
        File::put($targetFile, Yaml::dump($collection, 4, 2));

        $this->newLine();
        $this->info("Collection created: app-configs/setup/collections/{$name}.yml");

        return self::SUCCESS;
    }

    private function validateName(string $value): ?string
    {
        if (mb_strlen($value) < 2) {
            return 'Name must be at least 2 characters.';
        }
        if (! preg_match('/^[a-z][a-z0-9_]*$/', $value)) {
            return 'Name must be lowercase letters, numbers and underscores only.';
        }

        return null;
    }

    /**
     * @return array{field: string, label: string, type: string, span: int}
     */
    private function askForField(int $number): array
    {
        $this->newLine();
        $this->line("Field #{$number}:");

        $name = text(
            label: 'Field name',
            placeholder: 'name',
            required: true,
            validate: function (string $value) {
                if (! preg_match('/^[a-z][a-z0-9_.]*$/i', $value)) {
                    return 'Field name must contain only letters, numbers, dots and underscores.';
                }

                return null;
            },
        );

        $label = text(
            label: 'Label (or translation key)',
            placeholder: 'Name',
            required: true,
        );

        $type = select(
            label: 'Field type',
            options: SetupCollectionService::FIELD_TYPES,
            default: 'translatableText',
        );

        $span = (int) text(
            label: 'Span (1-12)',
            placeholder: '6',
            default: '6',
            validate: function (string $value) {
                $num = (int) $value;
                if ($num < 1 || $num > 12) {
                    return 'The span must be between 1 and 12.';
                }

                return null;
            },
        );

        return [
            'field' => $name,
            'label' => $label,
            'type' => $type,
            'span' => $span,
        ];
    }
}

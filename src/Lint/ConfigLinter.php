<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Data\CountSource;
use Noerd\Data\ScreenAccess;
use Noerd\Helpers\IconHelper;
use Noerd\Helpers\StepName;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdApp;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\ResourceAction;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceList;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\FeatureRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Services\YamlSchemaService;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Static checks over the app-configs YAML (`noerd:lint`).
 *
 * @internal
 */
final class ConfigLinter
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const LIST_COLUMN_TYPES = [
        'text', 'date', 'datetime', 'time', 'number', 'currency', 'bool', 'boolCheck', 'checkbox',
        'badge', 'badgeWithText', 'relationBadge', 'customAttribute', 'coloredText', 'preview', 'relationLink',
    ];

    /** Field types the detail block renders without a registration. */
    public const PLAIN_TYPES = [
        'text', 'number', 'date', 'datetime', 'time', 'month', 'week', 'email', 'password',
        'hidden', 'color', 'tel', 'url', 'search', 'range', 'block', 'spacer', 'file',
    ];

    private const BOM = "\xEF\xBB\xBF";

    /** A value that is a namespaced PHP class name, quoted or not. */
    private const CLASS_VALUE_PATTERN = '/^(?<lead>[ \t]*(?:-[ \t]+)?)(?<key>[A-Za-z_][A-Za-z0-9_]*)(?<colon>[ \t]*:[ \t]*)(?<quote>[\'"]?)\\\\?(?<class>[A-Z][A-Za-z0-9_]*(?:\\\\{1,2}[A-Z][A-Za-z0-9_]*)+)\k<quote>(?<tail>[ \t]*(?:#.*)?\r?\n?)$/';

    /** Top-level folders whose files carry a field layout. */
    private const FIELD_FOLDERS = ['details', 'dialogs', 'settings'];

    /** @var list<array{file: string, location: string, severity: string, message: string}> */
    private array $issues = [];

    /** @var list<string>|null the names of the registered tenant apps */
    private ?array $tenantApps = null;

    public function __construct(
        private readonly FieldTypeRegistryService $fieldTypeRegistryService,
        private readonly RelationFieldRegistryService $relationFieldRegistryService,
        private readonly YamlSchemaService $yamlSchemaService,
        private readonly SourceLinter $sourceLinter,
    ) {}

    /**
     * Lint every YAML file below the given app-configs directories.
     *
     * @param  list<string>  $directories
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(array $directories): array
    {
        $this->issues = [];
        $this->sourceLinter->readCollections($directories);

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            foreach (File::allFiles($directory) as $file) {
                if (in_array($file->getExtension(), ['yml', 'yaml'], true)) {
                    $this->lintFile($file->getPathname(), $file->getRelativePathname());
                }
            }
        }

        return $this->issues;
    }

    /**
     * @return list<string>
     */
    public function undefinedCollections(): array
    {
        return $this->sourceLinter->undefinedCollections();
    }

    private static function isListConfig(string $relativePath): bool
    {
        $segments = explode('/', str_replace(DIRECTORY_SEPARATOR, '/', $relativePath));

        return in_array('lists', array_slice($segments, 0, -1), true);
    }

    private function lintFile(string $path, string $relative): void
    {
        $source = (string) file_get_contents($path);

        // The runtime reads a BOM as part of the first key.
        if (str_starts_with($source, self::BOM)) {
            $this->add($path, '', self::ERROR, 'The file starts with a UTF-8 BOM — its first key is not recognised at render time. Save it without BOM.');
            $source = mb_substr($source, 1);
        }

        try {
            $config = Yaml::parse($source);
        } catch (ParseException $exception) {
            $this->add($path, '', self::ERROR, 'The YAML cannot be parsed: ' . $exception->getMessage());

            return;
        }

        // An empty `[]` or `{}` is the only block-compatible empty value.
        if (preg_match('/^[ \t-]*(?:[A-Za-z_][A-Za-z0-9_]*|"[^"]*"|\'[^\']*\')\s*:\s*(\{(?!\s*\}\s*$)|\[(?!\s*\]\s*$))|^[ \t]*-[ \t]+\{/m', $source)) {
            $this->add($path, '', self::WARNING, 'Flow-style YAML ({…} or […]) — noerd configs use block style.');
        }

        if (is_array($config) && self::isListConfig($relative)) {
            $this->lintListTypes($path, $config);
        }

        $segments = explode('/', str_replace(DIRECTORY_SEPARATOR, '/', $relative));
        $folder = $segments[1] ?? null;

        $kind = $this->yamlSchemaService->kindOf($relative);

        if (is_array($config) && $kind !== null) {
            foreach ($this->yamlSchemaService->validate($kind, $config) as $issue) {
                $this->add($path, $issue['location'], self::ERROR, $issue['message']);
            }
        }

        if (is_array($config)) {
            foreach ($this->sourceLinter->lint($config) as $issue) {
                $this->add($path, $issue['location'], self::ERROR, $issue['message']);
            }
        }

        if (is_array($config) && $relative === 'quick-menu.yml') {
            $this->lintQuickMenu($path, $config);
        }

        if (is_array($config) && $folder === 'collections') {
            $this->lintCollection($path, $config);
        }

        $this->lintClassValues($path, $source);

        if (! is_array($config)) {
            return;
        }

        $this->lintIcons($path, $config, []);

        $this->lintClosedPages($path, $config, []);

        if (basename($path) === 'navigation.yml') {
            $this->lintNavigationRoutes($path, $config, []);
        }

        if (in_array($folder, ['lists', 'details', 'dialogs', 'settings', 'custom', 'dashboards'], true)) {
            $this->lintChannels($path, $config);
            $this->lintEntryChannels($path, $config);
        }

        if (in_array($folder, ['lists', 'details', 'dialogs', 'settings', 'custom', 'dashboards'], true)) {
            $this->lintAccess($path, $config, $folder, basename($path, '.' . pathinfo($path, PATHINFO_EXTENSION)));
        }

        if (in_array($folder, self::FIELD_FOLDERS, true)) {
            $this->lintFields($path, $config['fields'] ?? [], 'fields');
            $this->lintRoutes($path, $config['actions'] ?? [], 'actions');
        }

        if ($folder === 'details') {
            $this->lintRelationTiles($path, $config['relations'] ?? []);
            $this->lintRoutes($path, $config['tabs'] ?? [], 'tabs', 'tab');
        }

        if ($folder === 'lists') {
            $this->lintBulkDelete($path, $config);
            $this->lintOpenRecord($path, $config);
            $this->lintRoutes($path, $config['actions'] ?? [], 'actions');
            $this->lintRoutes($path, $config['bulkActions'] ?? [], 'bulkActions');

            foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $index => $column) {
                if (is_array($column)) {
                    $this->lintRoutes($path, [$index => $column], 'columns', 'link of the column');
                    $this->lintRoutes($path, $column['actions'] ?? [], "columns[{$index}].actions", 'row menu entry');
                }
            }
        }

        if ($folder === 'dashboards') {
            foreach (is_array($config['sections'] ?? null) ? $config['sections'] : [] as $index => $section) {
                if (is_array($section)) {
                    $this->lintRoutes($path, $section['actions'] ?? [], "sections[{$index}].actions");
                    $this->lintRoutes($path, $section['cards'] ?? [], "sections[{$index}].cards", 'card');
                }
            }
        }
    }

    /**
     * An unknown channel breaks every page of the file; a file naming none exists nowhere.
     *
     * @param  array<string, mixed>  $config
     */
    private function lintChannels(string $path, array $config): void
    {
        if (($unknown = ScreenChannels::unknown($config)) !== []) {
            $this->add($path, ScreenChannels::KEY, self::ERROR, sprintf('The channels are %s, not %s.', implode(', ', ScreenChannels::NAMES), implode(', ', $unknown)));
        } elseif (ScreenChannels::known($config) === []) {
            $this->add($path, ScreenChannels::KEY, self::ERROR, 'The file names no channel, so it exists nowhere — not on the screen either. Name where it exists under `channels:` (' . implode(', ', ScreenChannels::NAMES) . ').');
        } elseif (basename(dirname($path)) === 'settings' && in_array(ResourceContext::API, ScreenChannels::known($config), true)) {
            $this->add($path, ScreenChannels::KEY, self::WARNING, 'The REST API serves no settings — remove `api`.');
        } elseif (in_array(basename(dirname($path)), ['dialogs', 'custom'], true) && in_array(ResourceContext::API, ScreenChannels::known($config), true)) {
            $this->add($path, ScreenChannels::KEY, self::WARNING, 'The REST API serves the records of resources only, no dialog or custom page — remove `api`.');
        } elseif (basename(dirname($path)) === 'dashboards' && array_diff(ScreenChannels::known($config), [ResourceContext::SCREEN]) !== []) {
            $this->add($path, ScreenChannels::KEY, self::WARNING, 'A dashboard exists on the screen only — name `screen` alone.');
        }
    }

    /**
     * The `channels:` of an entry may only narrow those of its file.
     *
     * @param  array<string, mixed>  $config
     */
    private function lintEntryChannels(string $path, array $config): void
    {
        $lists = array_intersect_key($config, array_flip(ScreenChannels::ENTRY_KEYS));

        foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $index => $column) {
            if (is_array($column) && is_array($column['actions'] ?? null)) {
                $lists["columns[{$index}].actions"] = $column['actions'];
            }
        }

        foreach ($lists as $key => $entries) {
            foreach (is_array($entries) ? $entries : [] as $index => $entry) {
                if (is_array($entry) && array_key_exists(ScreenChannels::KEY, $entry)) {
                    $this->lintEntryChannel($path, "{$key}[{$index}]", $entry, ScreenChannels::known($config));
                    $this->lintStepOnApi($path, "{$key}[{$index}]", $entry, $key === 'lookups');
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<string>|null  $file  the channels of the file; null: an entry of no such file (the quick menu)
     */
    private function lintEntryChannel(string $path, string $location, array $entry, ?array $file): void
    {
        $at = $location . '.' . ScreenChannels::KEY;
        $known = ScreenChannels::known($entry);
        $closed = $file === null ? [] : array_values(array_intersect(ScreenChannels::NAMES, array_diff($known, $file)));

        if (($unknown = ScreenChannels::unknown($entry)) !== []) {
            $this->add($path, $at, self::ERROR, sprintf('The channels are %s, not %s.', implode(', ', ScreenChannels::NAMES), implode(', ', $unknown)));
        } elseif ($known === []) {
            $this->add($path, $at, self::ERROR, 'The entry names no channel, so it is offered nowhere. Name its channels, or remove the key: it then counts wherever the file does.');
        } elseif ($closed !== []) {
            $this->add($path, $at, self::WARNING, sprintf('The file leaves out %s: the entry is not offered there. Open the channel under the `channels:` of the file, or remove it here.', implode(', ', $closed)));
        }
    }

    /**
     * An action, dialog or lookup never runs on the REST API, whatever its entry names.
     *
     * @param  array<string, mixed>  $entry
     */
    private function lintStepOnApi(string $path, string $location, array $entry, bool $isLookup): void
    {
        $isStep = $isLookup || array_intersect_key($entry, array_flip(['action', 'dialog', 'lookup'])) !== [];

        if ($isStep && in_array(ResourceContext::API, ScreenChannels::known($entry), true)) {
            $this->add($path, $location . '.' . ScreenChannels::KEY, self::WARNING, 'The REST API serves records only, no action, dialog or lookup — remove `api`.');
        }
    }

    /**
     * Every list, detail and settings YAML names `apps:` or `access:`; a list view takes its list's rule.
     *
     * @param  array<string, mixed>  $config
     */
    private function lintAccess(string $path, array $config, string $folder, string $name): void
    {
        $named = ScreenAccess::namedIn($config);

        if ($folder === 'lists' && str_contains($name, '--')) {
            if ($named) {
                $this->add($path, ScreenAccess::KEY_APPS, self::ERROR, 'A view of a list takes the rule of its list: remove `apps:` and `access:` here and name them in the list.');
            }

            return;
        }

        if (! $named && ($folder === 'dialogs' || ($folder === 'details' && str_ends_with($name, '-dialog')))) {
            return;
        }

        if (($problem = ScreenAccess::problem($config)) !== null) {
            $this->add($path, $problem['key'], self::ERROR, $problem['message']);

            return;
        }

        $known = $this->tenantAppNames();

        foreach ((array) ($config[ScreenAccess::KEY_APPS] ?? []) as $app) {
            if ($known !== [] && ! in_array(mb_strtoupper((string) $app), $known, true)) {
                $this->add($path, ScreenAccess::KEY_APPS, self::ERROR, sprintf('[%s] is no tenant app of the installation (%s).', $app, implode(', ', $known)));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function tenantAppNames(): array
    {
        try {
            return $this->tenantApps ??= NoerdApp::query()->pluck('name')->map(fn(mixed $name): string => mb_strtoupper((string) $name))->values()->all();
        } catch (Throwable) {
            return $this->tenantApps = [];
        }
    }

    /**
     * An entry behind a feature that is off may name a route its module did not register.
     *
     * @param  array<int|string, mixed>  $node
     * @param  list<int|string>  $location
     */
    private function lintNavigationRoutes(string $path, array $node, array $location): void
    {
        if (is_string($node['showIfFeature'] ?? null) && ! app(FeatureRegistryService::class)->enabled($node['showIfFeature'])) {
            return;
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $this->lintNavigationRoutes($path, $value, [...$location, $key]);
            } elseif (is_string($value) && in_array($key, ['route', 'newRoute'], true) && ! Route::has($value)) {
                $this->add($path, implode('.', [...$location, $key]), self::ERROR, "The route `{$value}` is not registered — the entry leads nowhere.");
            }
        }
    }

    /**
     * A link to a list or a form that no screen shows is left out.
     *
     * @param  array<int|string, mixed>  $node
     * @param  list<int|string>  $location
     */
    private function lintClosedPages(string $path, array $node, array $location): void
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $this->lintClosedPages($path, $value, [...$location, $key]);
            } elseif ($key === 'showIfFeature' && is_string($value) && ! app(FeatureRegistryService::class)->has($value)) {
                $this->add($path, implode('.', [...$location, $key]), self::WARNING, "No feature `{$value}` is registered — the entry is never shown.");
            } elseif (is_string($value) && in_array($key, ['route', 'newRoute'], true) && Route::has($value) && ! ResourceRoutes::opens($value)) {
                $this->add($path, implode('.', [...$location, $key]), self::WARNING, "No screen shows the page of `{$value}`: its YAML leaves `screen` out of `channels:` — the link is not shown.");
            }
        }
    }

    /**
     * Every `icon:` names a Lucide icon or an icon a module registered.
     *
     * @param  array<int|string, mixed>  $node
     * @param  list<string>  $location
     */
    private function lintIcons(string $path, array $node, array $location): void
    {
        foreach ($node as $key => $value) {
            $at = [...$location, (string) $key];

            if (is_array($value)) {
                $this->lintIcons($path, $value, $at);

                continue;
            }

            if ($key === 'icon' && is_string($value) && $value !== '' && ! IconHelper::isKnown($value)) {
                $this->add($path, implode('.', $at), self::ERROR, "The icon `{$value}` is no Lucide icon (lucide.dev) and no registered icon (`{module}::icons.{name}`).");
            }
        }
    }

    /**
     * A YAML names the key of a resource, never a PHP class.
     */
    private function lintClassValues(string $path, string $source): void
    {
        foreach ($this->classValuesIn($source) as $value) {
            $this->add($path, $value['key'] . ' (line ' . $value['line'] . ')', self::ERROR, $value['resource'] !== null
                ? sprintf('A YAML names a resource, never a PHP class: write `%s` instead of [%s].', $value['resource'], $value['class'])
                : sprintf('A YAML names a resource, never a PHP class: [%s] has no resource — write its resource class and name the key.', $value['class']));
        }
    }

    /**
     * @param  array<int, mixed>|mixed  $fields
     */
    private function lintFields(string $path, mixed $fields, string $location): void
    {
        if (! is_array($fields)) {
            return;
        }

        foreach ($fields as $index => $field) {
            if (! is_array($field)) {
                continue;
            }

            $at = $location . '[' . $index . ']';
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';

            if ($type === 'block') {
                $this->lintFields($path, $field['fields'] ?? [], $at . '.fields');

                continue;
            }

            if ($type !== 'spacer' && ! is_string($field['field'] ?? null) && app(FieldTypeRegistryService::class)->get($type)?->unbound !== true) {
                $this->add($path, $at, self::ERROR, 'The field has no `field`.');

                continue;
            }

            $at = $location . '[' . ($field['field'] ?? $index) . ']';

            // A polymorphic relation type lives in the field type registry only.
            if (str_ends_with($type, 'Relation') && ! $this->relationFieldRegistryService->has($type) && ! $this->fieldTypeRegistryService->has($type)) {
                $this->add($path, $at, self::ERROR, "The relation type `{$type}` is not registered — rendering throws.");
            } elseif (! str_ends_with($type, 'Relation') && ! $this->fieldTypeRegistryService->has($type) && ! in_array($type, self::PLAIN_TYPES, true)) {
                $this->add($path, $at, self::WARNING, "The field type `{$type}` is not registered — it renders as a plain input.");
            }

            if ($this->relationFieldRegistryService->has($type) && $this->relationFieldRegistryService->get($type)->modelClass === null) {
                $this->add($path, $at, self::WARNING, "The relation type `{$type}` names no `modelClass`: the chosen id is not checked and has no title.");
            }

            if ($this->relationFieldRegistryService->has($type) && ! ResourceRoutes::opens($this->relationFieldRegistryService->get($type)->listRoute)) {
                $this->add($path, $at, self::WARNING, "The list `{$type}` picks from has no screen: its YAML leaves `screen` out of `channels:` — nothing can be picked.");
            }

            if (! empty($field['readOnly']) && ! empty($field['required'])) {
                $this->add($path, $at, self::WARNING, 'The field is readOnly AND required — the user cannot fill it in.');
            }
        }
    }

    /**
     * `openRecord:` is `false`, the record itself or a target of its own, never both.
     *
     * @param  array<string, mixed>  $config
     */
    private function lintOpenRecord(string $path, array $config): void
    {
        $open = $config['openRecord'] ?? null;

        if (! is_array($open)) {
            return;
        }

        $route = $open['route'] ?? null;

        if ($route === null) {
            if (array_key_exists('arguments', $open)) {
                $this->add($path, 'openRecord.arguments', self::ERROR, '`openRecord.arguments` belongs to a target: name it with `route:`.');
            }

            return;
        }

        if (isset($open['as'])) {
            $this->add($path, 'openRecord', self::ERROR, '`openRecord` names a target (`route:`) or how the record opens (`as`) — not both.');
        }

        if (is_string($route) && ! Route::has($route)) {
            $this->add($path, 'openRecord', self::WARNING, "The route `{$route}` is not registered — the rows open nothing.");
        }
    }

    /**
     * The bulk delete is `enableBulkDelete: true`, never an entry of `bulkActions:`.
     *
     * @param  array<string, mixed>  $config
     */
    private function lintBulkDelete(string $path, array $config): void
    {
        foreach ((array) ($config['bulkActions'] ?? []) as $index => $action) {
            if (is_array($action) && ($action['action'] ?? null) === ResourceList::DELETE_SELECTED) {
                $this->add($path, 'bulkActions[' . $index . ']', self::ERROR, 'The bulk delete is no entry of `bulkActions:` — write the line `enableBulkDelete: true` instead.');
            }
        }
    }

    /**
     * An unknown column type is an error.
     *
     * @param  array<mixed>  $config
     */
    private function lintListTypes(string $path, array $config): void
    {
        foreach ((array) ($config['columns'] ?? []) as $index => $column) {
            if (! is_array($column) || ! array_key_exists('type', $column)) {
                continue;
            }

            $type = $column['type'];

            if (is_string($type) && ! in_array($type, self::LIST_COLUMN_TYPES, true)) {
                $this->add($path, 'columns[' . (is_string($column['field'] ?? null) ? $column['field'] : $index) . ']', self::ERROR, "The column type `{$type}` is unknown — the cell renders as plain text. Known types: " . implode(', ', self::LIST_COLUMN_TYPES) . '.');
            }
        }
    }

    /**
     * Every quick-menu step names a resource and one of its actions or dialogs.
     *
     * @param  array<mixed>  $config
     */
    private function lintQuickMenu(string $path, array $config): void
    {
        $registry = app(ResourceRegistry::class);

        foreach (is_array($config['buttons'] ?? null) ? $config['buttons'] : [] as $index => $button) {
            foreach (is_array($button) && is_array($button['actions'] ?? null) ? $button['actions'] : [] as $position => $action) {
                $at = "buttons[{$index}].actions[{$position}]";
                $key = is_array($action) ? ($action['resource'] ?? null) : null;
                $name = StepName::of($action);

                if (! is_string($key) || ! $registry->has($key)) {
                    $this->add($path, $at, self::ERROR, sprintf('No resource [%s] exists — the button cannot run the action.', is_scalar($key) ? (string) $key : ''));

                    continue;
                }

                if (array_key_exists(ScreenChannels::KEY, $action)) {
                    $this->lintEntryChannel($path, $at, $action, null);
                }

                $names = array_map(fn(ResourceAction $resourceAction): string => $resourceAction->name, $registry->get($key)->actions());

                if (! is_string($name) || ! in_array($name, $names, true)) {
                    $this->add($path, $at, self::ERROR, sprintf('The resource [%s] has no action `%s` — the button cannot run it.', $key, is_scalar($name) ? (string) $name : ''));
                }
            }
        }
    }

    /**
     * A setup collection's key is its file name in capitals.
     *
     * @param  array<mixed>  $config
     */
    private function lintCollection(string $path, array $config): void
    {
        $expected = mb_strtoupper(pathinfo($path, PATHINFO_FILENAME));

        if (array_key_exists('key', $config) && $config['key'] !== $expected) {
            $this->add($path, 'key', self::ERROR, "The key of a collection is its file name in capitals: `{$expected}`.");
        }
    }

    /**
     * Every configuration value naming an existing PHP class, with its resource key if there is one.
     *
     * @return list<array{line: int, key: string, class: string, resource: string|null}>
     */
    private function classValuesIn(string $source): array
    {
        $found = [];
        $lines = preg_split('/(?<=\n)/', str_starts_with($source, self::BOM) ? mb_substr($source, 1) : $source) ?: [];

        foreach ($this->configurationLines($lines) as $index => $line) {
            if (preg_match(self::CLASS_VALUE_PATTERN, $line, $match) !== 1) {
                continue;
            }

            $class = str_replace('\\\\', '\\', $match['class']);

            if (class_exists($class)) {
                $found[] = [
                    'line' => $index + 1,
                    'key' => $match['key'],
                    'class' => $class,
                    'resource' => $this->resourceKeyOf($class),
                ];
            }
        }

        return $found;
    }

    private function resourceKeyOf(string $class): ?string
    {
        try {
            return app(ResourceRegistry::class)->keyOfModel($class);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Every line except the content of a block scalar, which is text.
     *
     * @param  list<string>  $lines
     * @return array<int, string>
     */
    private function configurationLines(array $lines): array
    {
        $configuration = [];
        $scalarIndent = null;

        foreach ($lines as $index => $line) {
            $content = mb_rtrim($line, "\r\n");

            if ($scalarIndent !== null) {
                $indent = mb_strlen($content) - mb_strlen(mb_ltrim($content, " \t"));

                if (mb_trim($content) === '' || $indent > $scalarIndent) {
                    continue;
                }

                $scalarIndent = null;
            }

            $configuration[$index] = $line;

            // `key: |` or `- key: >-` (the key's column is the parent indent), `- |`.
            if (preg_match('/^(?<lead>\s*(?:-\s+)*)(?<rest>.*?)[|>][-+0-9]*\s*(?:#.*)?$/', $content, $match)
                && preg_match('/^(?:(?:"[^"]*"|\'[^\']*\'|[^\s#\'"][^#]*?)\s*:\s*)?$/', $match['rest'])
                && ($match['rest'] !== '' || str_contains($match['lead'], '-'))) {
                // The content of `key: |` is indented deeper than the key, that of `- |` deeper than the dash.
                $scalarIndent = $match['rest'] === ''
                    ? (int) mb_strrpos($match['lead'], '-')
                    : mb_strlen($match['lead']);
            }
        }

        return $configuration;
    }

    /**
     * A `route:` must be registered.
     *
     * @param  array<int, mixed>|mixed  $actions
     */
    private function lintRoutes(string $path, mixed $actions, string $location, string $what = 'button'): void
    {
        if (! is_array($actions)) {
            return;
        }

        foreach ($actions as $index => $action) {
            if (! is_array($action) || ! is_string($action['route'] ?? null)) {
                continue;
            }

            if (Route::has($action['route'])) {
                continue;
            }

            $this->add($path, $location . '[' . $index . ']', self::ERROR, "The route `{$action['route']}` is not registered — the {$what} is not shown.");
        }
    }

    /**
     * A relation tile without a registered `route:` is not shown.
     *
     * @param  array<int, mixed>|mixed  $tiles
     */
    private function lintRelationTiles(string $path, mixed $tiles): void
    {
        if (! is_array($tiles)) {
            $this->add($path, 'relations', self::ERROR, '`relations:` is a list of tiles (`label`, `icon`, `route`, `arguments`, `relation`).');

            return;
        }

        foreach ($tiles as $index => $tile) {
            $route = is_array($tile) ? ($tile['route'] ?? null) : null;

            if (! is_string($route) || $route === '') {
                $this->add($path, 'relations[' . $index . ']', self::ERROR, 'A relation tile opens its page by `route:` — without one the tile is not shown.');
            } elseif (! Route::has($route)) {
                $this->add($path, 'relations[' . $index . ']', self::ERROR, "The route `{$route}` is not registered — the relation tile is not shown.");
            }

            $problem = is_array($tile) && array_key_exists('count', $tile) ? CountSource::problem($tile['count']) : null;

            if ($problem !== null) {
                $this->add($path, 'relations[' . $index . '].count', self::ERROR, $problem);
            }
        }
    }

    private function add(string $path, string $location, string $severity, string $message): void
    {
        $this->issues[] = ['file' => $path, 'location' => $location, 'severity' => $severity, 'message' => $message];
    }
}

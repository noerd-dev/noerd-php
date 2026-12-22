<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Lint\ResourceDefinitionLinter;
use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\InvalidResourceDefinitionException;
use Noerd\Resources\Definition\ResourceDefinition;
use Noerd\Resources\Definition\ResourceDefinitionLoader;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Field;
use Noerd\Resources\ModelResource;
use Noerd\Resources\Operation;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\PicklistRegistryService;
use Noerd\Tests\Support\ResourceNamespace;
use Noerd\Tests\TestCase;

uses(TestCase::class);

class ZzDefinitionResource extends ModelResource
{
    public static function model(): string
    {
        return NoerdLanguage::class;
    }
}

final class ZzDefinitionNoModelResource extends ModelResource
{
    public static function model(): string
    {
        return stdClass::class;
    }
}

/**
 * @param  array<string, mixed>  $data
 */
function zzResourceDefinition(array $data, string $resource = ZzDefinitionResource::class, string $key = 'zz_language'): ResourceDefinition
{
    return ResourceDefinitionLoader::fromArray($key, $data, '/zz/Broken.php', $resource);
}

describe('the loader', function (): void {
    it('reads the contract with the defaults of a resource', function (): void {
        $definition = zzResourceDefinition([
            'plural' => 'zz_languages',
            'label' => 'language',
            'fields' => [
                'code' => ['type' => 'string', 'required' => true, 'max' => 5],
                'state' => ['type' => 'enum', 'values' => ['a', 'b']],
            ],
        ]);

        expect($definition->key)->toBe('zz_language')
            ->and($definition->operations)->toBe(Operation::cases())
            ->and($definition->tenantColumn)->toBe('tenant_id')
            ->and($definition->resource)->toBe(ZzDefinitionResource::class)
            ->and($definition->model)->toBe(NoerdLanguage::class)
            ->and($definition->ownsModel)->toBeTrue()
            ->and($definition->identifier)->toBeNull()
            ->and(array_map(fn(Field $field): string => $field->name, $definition->fields()))->toBe(['code', 'state']);
    });

    it('names the file, the key and the reason of an error', function (array $data, string $message, string $resource = ZzDefinitionResource::class): void {
        expect(fn() => zzResourceDefinition(['plural' => 'x', 'label' => 'x', ...$data], $resource))
            ->toThrow(InvalidResourceDefinitionException::class, $message);
    })->with([
        'the file' => [['colour' => 'red'], '/zz/Broken.php'],
        'an unknown key' => [['colour' => 'red'], 'is no key of a resource'],
        'a class of no resource' => [[], 'is no resource class', stdClass::class],
        'a model of no model' => [[], 'no Eloquent model', ZzDefinitionNoModelResource::class],
        'no label' => [['label' => null], 'is required'],
        'an empty label' => [['label' => ''], 'is a text'],
        'an unknown operation' => [['operations' => ['copy']], 'operations'],
        'operations that are no list' => [['operations' => ['list' => true]], 'is a list'],
        'operations that are no texts' => [['operations' => [1]], 'holds texts only'],
        'an unknown channel' => [['channels' => ['soap']], 'channels'],
        'a hint of no operation' => [['hints' => ['copy' => 'Copies.']], 'are keyed by operation'],
        'a hint that is no text' => [['hints' => ['update' => ['Keeps its parent.']]], 'are texts'],
        'fields without names' => [['fields' => [['type' => 'string']]], 'is a map of the fields by name'],
        'a field that is no map' => [['fields' => ['a' => 'string']], 'is a map'],
        'an unknown field type' => [['fields' => ['a' => ['type' => 'text']]], 'type must be one of'],
        'an unknown field key' => [['fields' => ['a' => ['type' => 'string', 'length' => 3]]], 'unknown key [length]'],
        'a list of table fields next to declared fields' => [['fields' => ['a' => ['type' => 'string']], 'readOnly' => ['a']], 'flags the field itself'],
    ]);

    it('refuses a name that is no key', function (): void {
        zzResourceDefinition(['plural' => 'x', 'label' => 'x'], key: 'Zz-Key');
    })->throws(InvalidResourceDefinitionException::class, 'is made of lower case letters');
});

describe('the directory', function (): void {
    beforeEach(function (): void {
        $this->steps = storage_path('framework/testing/zz-steps-' . getmypid());
        $this->thing = fn(array $resource = []): array => ['extends' => ZzDefinitionResource::class, 'list' => 'zzdef::zz-things-list', ...$resource];
    });

    afterEach(function (): void {
        (new ResourceDirectory())->clearCache();
        ResourceNamespace::forget('ZzSteps\\');
        File::deleteDirectory($this->steps);
        File::deleteDirectory(appConfigsPath('zzdef'));
    });

    it('finds the classes of a namespace by the key their name spells', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ($this->thing)()]);

        expect($directory->has('zz_definition_thing'))->toBeTrue()
            ->and($directory->keyOfPlural('zz_definition_things'))->toBe('zz_definition_thing')
            ->and($directory->keysOfModel(NoerdLanguage::class))->toContain('zz_definition_thing')
            ->and($directory->keysOfResource($directory->get('zz_definition_thing')->resource))->toBe(['zz_definition_thing']);
    });

    it('refuses one key declared twice', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ($this->thing)()]);
        $directory->addNamespace(ResourceNamespace::of(['ZzDefinitionThingResource' => ($this->thing)()]));

        expect(fn() => $directory->all())->toThrow(InvalidArgumentException::class, 'declared twice');
    });

    it('leaves out a class that names no screen', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ($this->thing)(['list' => null, 'layout' => null])]);

        expect($directory->all())->toBe([]);
    });

    it('lets the class win over its screens', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ($this->thing)(['contract' => ['label' => 'declared', 'operations' => ['list']]])]);

        expect($directory->get('zz_definition_thing')->label)->toBe('declared')
            ->and($directory->get('zz_definition_thing')->operations)->toBe([Operation::List]);
    });

    it('reads the channels off the screens, never off the class', function (): void {
        File::ensureDirectoryExists(appConfigsPath('zzdef/lists'));
        File::put(appConfigsPath('zzdef/lists/zz-things-list.yml'), "channels:\n  - screen\n  - mcp\ncolumns: []\n");

        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ($this->thing)(['contract' => ['channels' => ['api']]])]);

        expect($directory->get('zz_definition_thing')->channels)->toBe(['mcp']);
    });

    it('is read from its cache by the installation that wrote it alone', function (): void {
        $namespace = ResourceNamespace::of(['ZzDefinitionThingResource' => ($this->thing)()]);
        $directory = new ResourceDirectory();
        $directory->addNamespace($namespace);
        $directory->cache();
        ResourceNamespace::forget($namespace . '\\');

        expect($directory->get('zz_definition_thing')?->key)->toBe('zz_definition_thing')
            ->and((new ResourceDirectory())->get('zz_definition_thing'))->toBeNull();
    });

    it('finds steps in subfolders, caches them and names the files that are no steps', function (): void {
        foreach ([
            'Actions/Billing/ZzBillLanguage.php' => 'namespace ZzSteps\Actions\Billing; final class ZzBillLanguage extends \Noerd\Resources\Action { protected string $resource = \\' . NoerdLanguageResource::class . '::class; public function description(): string { return "Bills."; } public function handle(\Noerd\Models\NoerdLanguage $language): void {} }',
            'Actions/ZzHelper.php' => 'namespace ZzSteps\Actions; final class ZzHelper {}',
            'Lookups/ZzMisnamed.php' => 'namespace ZzSteps\Elsewhere; final class ZzMisnamed {}',
        ] as $file => $source) {
            File::ensureDirectoryExists(dirname("{$this->steps}/{$file}"));
            File::put("{$this->steps}/{$file}", "<?php\n\n{$source}\n");
        }
        ResourceNamespace::load('ZzSteps\\', $this->steps);
        $directory = new ResourceDirectory();
        $directory->addNamespace('ZzSteps\Resources');

        expect(array_keys($directory->actionsOf(NoerdLanguageResource::class)))->toContain('zz_bill_language')
            ->and(array_map(basename(...), array_keys($directory->strangers())))->toBe(['ZzHelper.php', 'ZzMisnamed.php']);

        $directory->cache();
        File::deleteDirectory($this->steps);
        $cached = new ResourceDirectory();
        $cached->addNamespace('ZzSteps\Resources');

        expect(array_keys($cached->actionsOf(NoerdLanguageResource::class)))->toContain('zz_bill_language');
    });
});

describe('the registry', function (): void {
    it('builds the resource class of a definition', function (): void {
        $resourceRegistry = app(ResourceRegistry::class);
        $resourceRegistry->register(ZzDefinitionResource::class, 'zz_defined_language', [
            'plural' => 'zz_defined_languages',
            'label' => 'language',
            'operations' => ['list', 'get'],
        ]);
        $resource = $resourceRegistry->get('zz_defined_language');

        expect($resource)->toBeInstanceOf(ZzDefinitionResource::class)
            ->and($resource->key())->toBe('zz_defined_language')
            ->and($resource->modelClass())->toBe(NoerdLanguage::class)
            ->and($resource->operations())->toBe([Operation::List, Operation::Get])
            ->and($resourceRegistry->byPlural('zz_defined_languages'))->toBe($resource);
    });

    it('names a resource by its class or its key', function (string $resource): void {
        expect(app(ResourceRegistry::class)->keyOf($resource))->toBe('noerd_language');
    })->with([
        'the class' => NoerdLanguageResource::class,
        'the class with a leading backslash' => '\\' . NoerdLanguageResource::class,
        'the key' => 'noerd_language',
    ]);

    it('refuses a class behind no resource', function (): void {
        app(ResourceRegistry::class)->keyOf(stdClass::class);
    })->throws(InvalidArgumentException::class, 'No resource [stdClass] is registered.');

    it('asks for the key when one class is behind several resources', function (): void {
        $resourceRegistry = app(ResourceRegistry::class);
        $resourceRegistry->register(NoerdLanguageResource::class, 'zz_twin', ['plural' => 'zz_twins', 'label' => 'twin']);

        $resourceRegistry->keyOf(NoerdLanguageResource::class);
    })->throws(InvalidArgumentException::class, 'is the class of several resources (noerd_language, zz_twin): name the key.');
});

describe('the linter', function (): void {
    it('reports what a contract names but the installation lacks', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ['extends' => ZzDefinitionResource::class, 'list' => 'zzdef::zz-things-list', 'contract' => [
            'fields' => [
                'owner' => ['type' => 'reference', 'resource' => 'zz_nowhere'],
                'colour' => ['type' => 'string', 'options' => 'zzMissingPicklist', 'rules' => ['alpha']],
            ],
        ]]]);

        $linter = new ResourceDefinitionLinter($directory, app(PicklistRegistryService::class));

        expect(array_column($linter->lint(), 'location'))->toEqualCanonicalizing(['owner', 'colour'])
            ->and($linter->rulesEscapes())->toBe(1);
    });

    it('reports a contract that does not load', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ['extends' => ZzDefinitionResource::class, 'list' => 'zzdef::zz-things-list', 'contract' => ['colour' => 'red']]]);

        $issues = (new ResourceDefinitionLinter($directory, app(PicklistRegistryService::class)))->lint();

        expect($issues)->toHaveCount(1)
            ->and($issues[0]['severity'])->toBe('error')
            ->and($issues[0]['message'])->toContain('is no key of a resource');
    });

    it('reports screens named without their app', function (): void {
        $directory = ResourceNamespace::directory(['ZzDefinitionThingResource' => ['extends' => ZzDefinitionResource::class, 'list' => 'zz-things-list']]);

        $issues = (new ResourceDefinitionLinter($directory, app(PicklistRegistryService::class)))->lint();

        expect(array_column($issues, 'severity', 'location'))->toBe(['screens' => 'error']);
    });
});

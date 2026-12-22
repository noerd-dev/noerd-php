<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Noerd\Data\FieldTypeDefinition;
use Noerd\Data\RelationFieldDefinition;
use Noerd\Database\Seeders\NoerdSettingsSeeder;
use Noerd\Providers\NoerdModuleServiceProvider;
use Noerd\Services\DemoSeederRegistryService;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\PicklistRegistryService;
use Noerd\Services\RelationFieldRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

class ZzModulePingCommand extends Command
{
    protected $signature = 'zzmod:ping';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

class ZzModuleDemoSeeder extends Seeder
{
    public function run(): void {}
}

/** A module that declares everything a provider can; its files are written by the tests. */
class ZzModuleServiceProvider extends NoerdModuleServiceProvider
{
    public static string $root = '';

    public static bool $registered = false;

    public static bool $booted = false;

    protected string $moduleKey = 'zzmod';

    protected array $commands = [ZzModulePingCommand::class];

    protected array $configs = ['zzmod'];

    protected array $seeders = [ZzModuleDemoSeeder::class];

    protected function registerModule(): void
    {
        self::$registered = true;
    }

    protected function bootModule(): void
    {
        self::$booted = true;
    }

    protected function relationFields(): array
    {
        return ['zzModThingRelation' => RelationFieldDefinition::model('zzmod.things')];
    }

    protected function fieldTypes(): array
    {
        return ['zzModColor' => FieldTypeDefinition::element('zzmod::color')];
    }

    protected function picklists(): array
    {
        return ['zzModStates' => fn(): array => ['a' => 'A']];
    }

    protected function moduleRoot(): string
    {
        return self::$root;
    }
}

beforeEach(function (): void {
    $root = storage_path('framework/testing/zz-module-provider');
    ZzModuleServiceProvider::$root = $root;
    ZzModuleServiceProvider::$registered = false;
    ZzModuleServiceProvider::$booted = false;

    File::ensureDirectoryExists($root . '/resources/views');
    File::ensureDirectoryExists($root . '/resources/lang');
    File::ensureDirectoryExists($root . '/routes');
    File::ensureDirectoryExists($root . '/config');

    File::put($root . '/resources/views/plain.blade.php', 'plain view');
    File::put($root . '/resources/lang/de.json', json_encode(['Zz Hello' => 'Zz Hallo']));
    File::put($root . '/routes/zzmod-routes.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('zzmod/thing', fn () => 'ok')->name('zzmod.thing');\n");
    File::put($root . '/config/zzmod.php', "<?php\n\nreturn ['flag' => 'merged'];\n");

    $this->app->register(new ZzModuleServiceProvider($this->app));
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    File::deleteDirectory(ZzModuleServiceProvider::$root);
});

it('loads the views, translations, routes and config of the module and runs its hooks', function (): void {
    expect(view('zzmod::plain')->render())->toBe('plain view')
        ->and(__('Zz Hello', [], 'de'))->toBe('Zz Hallo')
        ->and(Route::has('zzmod.thing'))->toBeTrue()
        ->and(config('zzmod.flag'))->toBe('merged')
        ->and(ZzModuleServiceProvider::$registered)->toBeTrue()
        ->and(ZzModuleServiceProvider::$booted)->toBeTrue();
});

it('registers the commands, relation fields, field types and picklists it declares', function (): void {
    expect(array_keys(app(Kernel::class)->all()))->toContain('zzmod:ping')
        ->and(app(RelationFieldRegistryService::class)->has('zzModThingRelation'))->toBeTrue()
        ->and(app(FieldTypeRegistryService::class)->has('zzModColor'))->toBeTrue()
        ->and(app(PicklistRegistryService::class)->has('zzModStates'))->toBeTrue();
});

it('registers its demo seeders once, behind those of the core', function (): void {
    $this->app->register(new ZzModuleServiceProvider($this->app), force: true);

    $seeders = app(DemoSeederRegistryService::class)->all();

    expect(array_values(array_intersect($seeders, [NoerdSettingsSeeder::class, ZzModuleDemoSeeder::class])))
        ->toBe([NoerdSettingsSeeder::class, ZzModuleDemoSeeder::class]);
});

it('refuses a provider without a module key', function (): void {
    $provider = new class ($this->app) extends NoerdModuleServiceProvider {};

    expect(fn() => $provider->boot())->toThrow(LogicException::class, 'must declare its $moduleKey');
});

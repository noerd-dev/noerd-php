<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Noerd\CustomPages\CustomPage;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdSettings;
use Noerd\Resources\Dialog;
use Noerd\Resources\ModelResource;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Writes a package with the YAMLs (`{app}/{folder}/{name}`) and one class, and answers the class.
 *
 * @param  class-string  $parent
 * @param  list<string>  $yamls
 */
function zzPackageClass(string $folder, string $class, string $parent, array $yamls, string $body = ''): string
{
    $namespace = 'ZzPackage' . Str::random(8);
    $root = storage_path("framework/testing/zz-package-yaml/{$namespace}");
    File::ensureDirectoryExists("{$root}/src/{$folder}");
    File::put("{$root}/composer.json", '{}');

    foreach ($yamls as $yaml) {
        File::ensureDirectoryExists(dirname("{$root}/app-configs/{$yaml}.yml"));
        File::put("{$root}/app-configs/{$yaml}.yml", "apps:\n  - ZZ\nchannels:\n  - screen\n");
    }

    $file = "{$root}/src/{$folder}/{$class}.php";
    File::put($file, "<?php\n\nnamespace {$namespace};\n\nclass {$class} extends \\{$parent}\n{\n{$body}\n}\n");
    require $file;

    return "{$namespace}\\{$class}";
}

/**
 * @param  list<string>  $yamls
 */
function zzPackageResource(array $yamls, string $body = ''): ModelResource
{
    $model = 'public static function model(): string { return \\' . NoerdLanguage::class . '::class; }';

    return app(zzPackageClass('Resources', 'ZzOfferResource', ModelResource::class, $yamls, "{$model}\n{$body}"));
}

/**
 * @param  list<string>  $yamls
 */
function zzPackageDialog(array $yamls, string $body = ''): Dialog
{
    $methods = "public function description(): string { return 'zz'; }\npublic function handle(): void {}";

    return app(zzPackageClass('Dialogs', 'ZzCloseTicket', Dialog::class, $yamls, "{$methods}\n{$body}"));
}

/**
 * @param  list<string>  $yamls
 */
function zzPackageSettings(array $yamls): Settings
{
    $model = 'public function model(): string { return \\' . NoerdSettings::class . '::class; }';

    return app(zzPackageClass('Settings', 'ZzShopSettingsDefinition', Settings::class, $yamls, $model));
}

afterEach(function (): void {
    File::deleteDirectory(storage_path('framework/testing/zz-package-yaml'));
    File::deleteDirectory(appConfigsPath('zz-app'));
    StaticConfigHelper::flushRuntimeCaches();
});

describe('a resource', function (): void {
    it('finds its list and its detail by the model', function (): void {
        $resource = zzPackageResource(['zz-app/lists/noerd-languages-list', 'zz-app/details/noerd-language-detail']);

        expect($resource->listYaml())->toBe('zz-app::noerd-languages-list')
            ->and($resource->detailYaml())->toBe('zz-app::noerd-language-detail');
    });

    it('takes the YAML it declares, and none for false', function (): void {
        $resource = zzPackageResource(['zz-app/details/noerd-language-detail'], <<<'PHP'
            protected string|false|null $listYaml = 'zz-app::inbox-list';
            protected string|false|null $detailYaml = false;
            PHP);

        expect($resource->listYaml())->toBe('zz-app::inbox-list')
            ->and($resource->detailYaml())->toBeNull();
    });
});

describe('a dialog', function (): void {
    it('finds its YAML by the class', function (): void {
        expect(zzPackageDialog(['zz-app/dialogs/zz-close-ticket-dialog'])->yaml())->toBe('zz-app::zz-close-ticket-dialog');
    });

    it('takes the YAML it declares', function (): void {
        $dialog = zzPackageDialog(['zz-app/dialogs/zz-close-ticket-dialog'], 'protected ?string $yaml = \'zz-app::ticket-dialog\';');

        expect($dialog->yaml())->toBe('zz-app::ticket-dialog');
    });

    it('is refused without a YAML', function (): void {
        expect(fn() => zzPackageDialog([])->yaml())->toThrow(LogicException::class, 'has no YAML');
    });
});

describe('settings', function (): void {
    it('find their YAML by the class without Definition', function (): void {
        expect(zzPackageSettings(['zz-app/settings/zz-shop-settings'])->yaml())->toBe('zz-app::zz-shop-settings');
    });

    it('may have no YAML', function (): void {
        expect(zzPackageSettings([])->yaml())->toBeNull();
    });

    it('without a class find it by the model and are listed by noerd:channels', function (): void {
        $model = zzPackageClass('Models', 'ZzSoloSettings', NoerdSettings::class, ['zz-app/settings/zz-solo-settings']);
        writeScreenYaml('zz-app::zz-solo-settings', ['apps' => ['ZZSOLO'], 'channels' => ['screen'], 'fields' => []], 'settings');
        StaticConfigHelper::flushRuntimeCaches();

        Route::middleware('noerd')->group(fn() => Route::noerd('zz/solo', $model));
        Route::getRoutes()->refreshNameLookups();

        expect(app(SettingsRegistry::class)->get('zz-app')->yaml())->toBe('zz-app::zz-solo-settings')
            ->and(Artisan::call('noerd:channels', ['--app' => 'ZZSOLO', '--json' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('zz.solo');
    });
});

describe('a custom page', function (): void {
    it('finds its YAML by the class', function (): void {
        $customPage = zzPackageClass('CustomPages', 'ZzBoardCustom', CustomPage::class, ['zz-app/custom/zz-board-custom', 'zz-app/custom/zz-other-custom']);

        expect(app($customPage)->yaml())->toBe('zz-app::zz-board-custom');
    });

    it('is refused without exactly one YAML', function (array $yamls, string $reason): void {
        $customPage = zzPackageClass('CustomPages', 'ZzBoardCustom', CustomPage::class, $yamls);

        expect(fn() => app($customPage)->yaml())->toThrow(LogicException::class, $reason);
    })->with([
        'none' => [[], 'has no YAML'],
        'one in two apps' => [['zz-app/custom/zz-board-custom', 'zz-other/custom/zz-board-custom'], 'has several YAMLs'],
    ]);
});

<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

/** Publishes the app configs of the fixture module; a test switches off what must be noticed. */
final class ZzUpdateModuleCommand extends Command
{
    public static string $source = '';

    public static bool $publishes = true;

    public static bool $forces = true;

    protected $signature = 'noerd:update-zz-module {--force}';

    public function handle(): int
    {
        $target = appConfigsPath('zz-module');

        if (self::$publishes && (! File::isDirectory($target) || (self::$forces && $this->option('force')))) {
            File::copyDirectory(self::$source, $target);
        }

        return self::SUCCESS;
    }
}

beforeEach(function (): void {
    $this->module = storage_path('framework/testing/zz-module-helper');
    File::ensureDirectoryExists($this->module . '/app-configs/zz-module/lists');
    File::put($this->module . '/app-configs/zz-module/lists/zz-things-list.yml', "title: Zz Things\n");

    ZzUpdateModuleCommand::$source = $this->module . '/app-configs/zz-module';
    ZzUpdateModuleCommand::$publishes = true;
    ZzUpdateModuleCommand::$forces = true;
    app(Kernel::class)->registerCommand(new ZzUpdateModuleCommand());

    $this->assertPublishes = fn() => assertModuleUpdateCommandPublishesConfigs('noerd:update-zz-module', $this->module, 'zz-module');
});

afterEach(function (): void {
    File::deleteDirectory($this->module);
    File::deleteDirectory(appConfigsPath('zz-module'));
});

it('passes an update command that publishes the app configs and leaves those of the project alone', function (): void {
    File::ensureDirectoryExists(appConfigsPath('zz-module'));
    File::put(appConfigsPath('zz-module/zz-own.yml'), "title: Zz Own\n");

    ($this->assertPublishes)();

    expect(array_map(fn(SplFileInfo $file): string => $file->getFilename(), File::allFiles(appConfigsPath('zz-module'))))->toBe(['zz-own.yml'])
        ->and(File::get(appConfigsPath('zz-module/zz-own.yml')))->toBe("title: Zz Own\n");
});

it('fails for an update command that does not publish as it must', function (bool $publishes, bool $forces, string $reason): void {
    ZzUpdateModuleCommand::$publishes = $publishes;
    ZzUpdateModuleCommand::$forces = $forces;

    expect($this->assertPublishes)->toThrow(AssertionFailedError::class, $reason);
})->with([
    'nothing published' => [false, true, 'update did not publish lists/zz-things-list.yml'],
    'a changed copy kept with --force' => [true, false, 'Zz Local Change'],
]);

it('fails for a module without app configs', function (): void {
    File::deleteDirectory($this->module . '/app-configs');

    expect($this->assertPublishes)->toThrow(AssertionFailedError::class, 'Module ships no app-configs/zz-module directory.');
});

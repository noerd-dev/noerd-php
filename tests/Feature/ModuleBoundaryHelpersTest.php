<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

/**
 * @param  array<string, mixed>  $composer
 */
function zzWriteBoundaryModule(string $dir, string $name, string $namespace, array $composer = []): void
{
    File::ensureDirectoryExists($dir . '/src');
    File::put($dir . '/composer.json', json_encode(array_merge([
        'name' => $name,
        'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']],
    ], $composer), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

beforeEach(function (): void {
    $this->root = storage_path('framework/testing/zz-boundary');
    $this->module = $this->root . '/zz-module';

    zzWriteBoundaryModule($this->root . '/zz-other', 'zz/other', 'ZzOther');
    zzWriteBoundaryModule($this->root . '/zz-optional', 'zz/optional', 'ZzOptional');
    zzWriteBoundaryModule($this->root . '/zz-forbidden', 'zz/forbidden', 'ZzForbidden');
    zzWriteBoundaryModule($this->module, 'zz/module', 'ZzModule', [
        'require' => ['noerd/framework' => '*', 'zz/other' => '*'],
        'extra' => ['noerd' => ['boundary' => [
            'forbidden' => ['ZzForbidden\\'],
            'allowed' => ['zz/optional' => 'class_exists-guarded optional integration'],
        ]]],
    ]);
    File::put($this->module . '/src/Thing.php', "<?php\n\nuse ZzOther\\Thing;\n");
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

it('passes a module that declares what it uses and references nothing forbidden', function (): void {
    assertModuleBoundary($this->module);
    assertModuleDependenciesDeclared($this->module);
    assertModuleDoesNotReference($this->module, ['ZzForbidden\\', 'zz/forbidden']);
});

it('fails on a reference to an undeclared sibling and names the file', function (string $file, string $content): void {
    File::ensureDirectoryExists(dirname("{$this->module}/{$file}"));
    File::put("{$this->module}/{$file}", $content);

    expect(fn() => assertModuleDependenciesDeclared($this->module))
        ->toThrow(AssertionFailedError::class, $file);
})->with([
    'in the source' => ['src/Leak.php', "<?php\n\nuse ZzOptional\\Export;\n"],
    'in the tests' => ['tests/LeakTest.php', "<?php\n\nuse ZzOptional\\Export;\n"],
    'in a YAML' => ['app-configs/zz/lists/leaks-list.yml', "model: ZzOptional\\\\Export\n"],
]);

it('passes a reference to a sibling composer.json or the caller allows', function (): void {
    File::put($this->module . '/src/Export.php', "<?php\n\nuse ZzOptional\\Export;\n");

    assertModuleDependenciesDeclared($this->module, ['zz/optional']);
    assertModuleBoundary($this->module);
});

it('fails on a reference to a forbidden namespace, in PHP and in the escaped YAML form', function (): void {
    File::put($this->module . '/src/Cross.php', "<?php\n\nuse ZzForbidden\\Party;\n");

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'src/Cross.php references ZzForbidden\\');

    File::delete($this->module . '/src/Cross.php');
    File::ensureDirectoryExists($this->module . '/app-configs/zz/lists');
    File::put($this->module . '/app-configs/zz/lists/things-list.yml', "model: ZzForbidden\\\\Party\n");

    expect(fn() => assertModuleDoesNotReference($this->module, ['ZzForbidden']))
        ->toThrow(AssertionFailedError::class, 'app-configs/zz/lists/things-list.yml references ZzForbidden\\');
});

it('fails when composer.json requires a forbidden package, although it is declared then', function (): void {
    zzWriteBoundaryModule($this->module, 'zz/module', 'ZzModule', [
        'require' => ['noerd/framework' => '*', 'zz/forbidden' => '*'],
        'extra' => ['noerd' => ['boundary' => ['forbidden' => ['ZzForbidden\\']]]],
    ]);
    File::put($this->module . '/src/Thing.php', "<?php\n\nuse ZzForbidden\\Party;\n");

    assertModuleDependenciesDeclared($this->module);

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'composer.json requires zz/forbidden');
    expect(fn() => assertModuleDoesNotReference($this->module, ['zz/forbidden']))
        ->toThrow(AssertionFailedError::class, 'composer.json requires zz/forbidden');
});

it('ignores the boundary test and the agent guidelines of the module', function (): void {
    File::ensureDirectoryExists($this->module . '/tests/Feature');
    File::ensureDirectoryExists($this->module . '/resources/boost/guidelines');
    File::put($this->module . '/tests/Feature/ModuleBoundaryTest.php', "<?php\n\n// never ZzForbidden\\Party\n");
    File::put($this->module . '/resources/boost/guidelines/core.blade.php', "Never reference `ZzForbidden\\` here.\n");

    assertModuleBoundary($this->module);
});

it('runs only the dependency guard for a module without a boundary block', function (): void {
    zzWriteBoundaryModule($this->module, 'zz/module', 'ZzModule', [
        'require' => ['noerd/framework' => '*', 'zz/forbidden' => '*'],
    ]);
    File::put($this->module . '/src/Thing.php', "<?php\n\nuse ZzForbidden\\Party;\n");

    assertModuleBoundary($this->module);

    File::put($this->module . '/src/Leak.php', "<?php\n\nuse ZzOther\\Thing;\n");

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'zz/other');
});

it('accepts only static classes in the folder Helpers', function (): void {
    File::ensureDirectoryExists($this->module . '/src/Helpers');
    File::put($this->module . '/src/Helpers/ZzStatic.php', <<<'PHP'
        <?php

        final class ZzStatic
        {
            private static array $memo = [];

            private function __construct() {}

            public static function greet(string $name): string
            {
                $object = new class {
                    public string $inner = '';

                    public function inner(): void {}
                };

                return "Hello {$name}";
            }
        }
        PHP);

    assertModuleBoundary($this->module);

    File::put($this->module . '/src/Helpers/ZzInstance.php', "<?php\n\nfinal class ZzInstance\n{\n    public function greet(): void {}\n}\n");

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'ZzInstance.php: public function greet(): void');

    File::put($this->module . '/src/Helpers/ZzInstance.php', "<?php\n\nfinal class ZzInstance\n{\n    private ?string \$name = null;\n}\n");

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'ZzInstance.php: private ?string $name');
});

it('accepts only classes named Service in the folder Services', function (): void {
    File::ensureDirectoryExists($this->module . '/src/Services/Nested');
    File::put($this->module . '/src/Services/Nested/ZzGreeterService.php', "<?php\n\nfinal class ZzGreeterService {}\n");

    assertModuleBoundary($this->module);

    File::put($this->module . '/src/Services/Nested/ZzGreeter.php', "<?php\n\nfinal class ZzGreeter {}\n");

    expect(fn() => assertModuleBoundary($this->module))
        ->toThrow(AssertionFailedError::class, 'ZzGreeter.php');
});

<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Noerd\Commands\NoerdInstallCommand;
use Noerd\Helpers\HostFrontend;
use Noerd\Helpers\ModuleInstallContext;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** The installer cut down to its frontend steps. */
class ZzFrontendInstallProbeCommand extends NoerdInstallCommand
{
    public static ?string $checkout = null;

    protected $signature = 'noerd:install-zz-frontend-probe {--build} {--force}';

    public function handle(): int
    {
        $this->setUpHostFrontend();
        $this->runNpmBuild();

        return self::SUCCESS;
    }

    protected function localFrontendCheckout(string $package): ?string
    {
        return $package === HostFrontend::PACKAGE ? self::$checkout : null;
    }
}

function zzFrontendFile(string $path, string $contents): string
{
    File::ensureDirectoryExists(dirname(base_path($path)));
    File::put(base_path($path), $contents);

    return base_path($path);
}

/**
 * @param  array<string, string>  $devDependencies
 */
function zzPackageJson(array $devDependencies): string
{
    return zzFrontendFile('package.json', json_encode(['private' => true, 'scripts' => ['build' => 'vite build'], 'devDependencies' => $devDependencies], JSON_PRETTY_PRINT));
}

beforeEach(function (): void {
    $this->originalBasePath = $this->app->basePath();
    $this->hostPath = storage_path('framework/testing/zz-host-frontend');
    File::ensureDirectoryExists($this->hostPath);
    $this->app->setBasePath($this->hostPath);

    $this->npmCommands = [];
    Process::fake(function (PendingProcess $process) {
        $this->npmCommands[] = implode(' ', (array) $process->command);

        return Process::result();
    });

    ZzFrontendInstallProbeCommand::$checkout = null;
    $this->app[Kernel::class]->registerCommand(new ZzFrontendInstallProbeCommand());
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostPath);
    ModuleInstallContext::reset();
});

describe('the files', function (): void {
    it('gives a project without a frontend everything noerd needs to build', function (): void {
        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])->assertSuccessful();

        $packages = array_map(fn(string $package, string $version): string => "{$package}@{$version}", array_keys(HostFrontend::NPM_PACKAGES), HostFrontend::NPM_PACKAGES);

        expect(File::get(base_path(HostFrontend::SCRIPT)))->toContain('createNoerdApp(')
            ->and(File::get(base_path(HostFrontend::STYLE)))->toContain("@import '@noerd/react/css/noerd.css'")
            ->and(File::get(base_path('vite.config.ts')))->toContain(HostFrontend::SCRIPT)->toContain(HostFrontend::STYLE)->toContain('noerd()')
            ->and(File::json(base_path('package.json'))['scripts']['build'])->toBe('vite build')
            ->and($this->npmCommands)->toBe(['npm install ' . implode(' ', $packages) . ' --save-dev', 'npm run build']);
    });

    it('builds noerd next to the frontend of an existing application', function (): void {
        $script = zzFrontendFile('resources/js/app.ts', "import './bootstrap'\n");
        $style = zzFrontendFile('resources/css/app.css', "@import 'tailwindcss';\n");
        $packageJson = zzPackageJson(['vite' => '^8.0.0']);
        $declared = File::get($packageJson);
        $viteConfig = zzFrontendFile('vite.config.js', <<<'JS'
            import { defineConfig } from 'vite';
            import laravel from 'laravel-vite-plugin';

            export default defineConfig({
                plugins: [
                    laravel({
                        input: ['resources/css/app.css', 'resources/js/app.ts'],
                    }),
                ],
            });

            JS);

        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])
            ->expectsOutputToContain('Updated: vite.config.js')
            ->assertSuccessful();

        expect(File::get($script))->toBe("import './bootstrap'\n")
            ->and(File::get($style))->toBe("@import 'tailwindcss';\n")
            ->and(File::get($packageJson))->toBe($declared)
            ->and(File::get($viteConfig))
            ->toContain("'resources/css/app.css', 'resources/js/app.ts', '" . implode("', '", HostFrontend::ENTRIES) . "'")
            ->toContain("import noerd from '@noerd/react/vite';")
            ->toContain("        noerd(),\n")
            ->and(File::exists(base_path('vite.config.ts')))->toBeFalse();
    });

    it('keeps a noerd entry the project changed, also with --force', function (): void {
        $script = zzFrontendFile(HostFrontend::SCRIPT, "// changed by the project\n");

        $this->artisan('noerd:install-zz-frontend-probe', ['--force' => true, '--build' => true])->assertSuccessful();

        expect(File::get($script))->toBe("// changed by the project\n");
    });

    it('names the lines to add to a Vite config it cannot change and skips npm', function (): void {
        $content = "import { defineConfig } from 'vite'\nimport { plugins } from './build/plugins'\n\nexport default defineConfig({ plugins })\n";
        $viteConfig = zzFrontendFile('vite.config.ts', $content);

        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])
            ->expectsOutputToContain('vite.config.ts does not build noerd\'s frontend yet')
            ->expectsOutputToContain("import noerd from '@noerd/react/vite'")
            ->expectsOutputToContain('Skipping npm')
            ->assertSuccessful();

        expect(File::get($viteConfig))->toBe($content)
            ->and($this->npmCommands)->toBe([]);
    });
});

describe('npm', function (): void {
    beforeEach(function (): void {
        $this->reactPackage = HostFrontend::PACKAGE . '@' . HostFrontend::NPM_PACKAGES[HostFrontend::PACKAGE];
        zzPackageJson(array_diff_key(HostFrontend::NPM_PACKAGES, [HostFrontend::PACKAGE => true]));
    });

    it('installs only the packages the project lacks', function (): void {
        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])->assertSuccessful();

        expect($this->npmCommands)->toBe(["npm install {$this->reactPackage} --save-dev", 'npm run build']);
    });

    it('installs the @noerd/react checkout beside a core that is a checkout itself', function (): void {
        ZzFrontendInstallProbeCommand::$checkout = base_path('checkouts/noerd-react');
        File::ensureDirectoryExists(ZzFrontendInstallProbeCommand::$checkout);

        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])->assertSuccessful();

        expect($this->npmCommands[0])->toBe('npm install @noerd/react@file:checkouts/noerd-react --save-dev');
    });

    it('refuses to build with a version noerd cannot run with', function (string $package, string $declared, string $reason): void {
        zzPackageJson([$package => $declared]);

        $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])
            ->expectsOutputToContain($reason)
            ->expectsOutputToContain('Skipping npm')
            ->assertSuccessful();

        expect($this->npmCommands)->toBe([]);
    })->with([
        'Tailwind' => ['tailwindcss', '^3.4.0', 'tailwindcss ^3.4.0 — noerd needs version 4'],
        'Vite' => ['vite', '^7.0.0', 'vite ^7.0.0 — noerd needs version 8'],
    ]);

    it('asks before it installs and builds', function (string $answer, int $commands): void {
        $this->artisan('noerd:install-zz-frontend-probe')
            ->expectsConfirmation('Would you like to install the npm packages noerd needs and run "npm run build"?', $answer)
            ->assertSuccessful();

        expect($this->npmCommands)->toHaveCount($commands);
    })->with([
        'accepted' => ['yes', 2],
        'declined' => ['no', 0],
    ]);

    it('hands npm over to the module it is installed for', function (): void {
        ModuleInstallContext::asDependency(fn() => $this->artisan('noerd:install-zz-frontend-probe', ['--build' => true])->assertSuccessful()->run());

        expect($this->npmCommands)->toBe([])
            ->and(ModuleInstallContext::takeDeferredNpmPackages())->toBe([$this->reactPackage])
            ->and(ModuleInstallContext::takeDeferredNpmBuild())->toBeTrue();
    });

    it('names the commands to run by hand in a non-interactive run without --build', function (): void {
        $this->artisan('noerd:install-zz-frontend-probe', ['--no-interaction' => true])
            ->expectsOutputToContain("npm install {$this->reactPackage} --save-dev && npm run build")
            ->assertSuccessful();

        expect($this->npmCommands)->toBe([]);
    });
});

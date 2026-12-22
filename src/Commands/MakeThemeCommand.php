<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Noerd\Helpers\HostFrontend;
use Noerd\Helpers\ModulesPath;

/**
 * Scaffold a form theme: the theme.yml and the look of the default theme.
 */
final class MakeThemeCommand extends Command
{
    public const PROJECT_FOLDER = HostFrontend::THEMES;

    public const MODULE_FOLDER = HostFrontend::MODULE_FOLDER . '/fields/themes';

    protected $signature = 'noerd:make-theme {name : The theme name (folder name, kebab-case)}
        {--module= : Create the theme inside that local module instead of the project}';

    protected $description = 'Scaffold a new form theme from the look of the default theme';

    public function handle(): int
    {
        $name = Str::kebab((string) $this->argument('name'));

        if ($name === '' || ! preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
            $this->error('The theme name must be kebab-case (a-z, 0-9, dashes).');

            return self::FAILURE;
        }

        $module = $this->option('module');

        if ($module && ! File::isDirectory(ModulesPath::absolute($module))) {
            $this->error("Module [{$module}] does not exist.");

            return self::FAILURE;
        }

        $target = $module
            ? ModulesPath::absolute($module . '/' . self::MODULE_FOLDER . "/{$name}")
            : base_path(self::PROJECT_FOLDER . "/{$name}");

        if (File::isDirectory($target)) {
            $this->error("Theme folder already exists: {$target}");

            return self::FAILURE;
        }

        $source = $this->defaultThemeSource();

        if (! File::exists($source . '/look.tsx')) {
            $this->error('The default theme was not found: ' . $source);
            $this->line('Install the frontend package first (npm install), then run the command again.');

            return self::FAILURE;
        }

        $this->copyTheme($source, $target, $name);

        $this->info("Theme [{$name}] created at: {$target}");
        $this->line('Edit theme.yml (label, grid, button size) and look.tsx (the row and the classes of the controls).');
        $this->line('An element that needs more is a file beside them, named like the element: input-select.tsx.');
        $this->newLine();

        foreach ($module ? $this->moduleHints((string) $module) : $this->projectHints() as $line) {
            $this->line($line);
        }

        $this->line("Select it with `'theme' => '{$name}'` under `appearance` in config/noerd.php and run \"npm run build\".");

        return self::SUCCESS;
    }

    private function defaultThemeSource(): string
    {
        return base_path('node_modules/' . HostFrontend::PACKAGE . '/fields/themes/default');
    }

    /**
     * The look imports relatively inside the package; a copy outside names the package.
     */
    private function copyTheme(string $source, string $target, string $name): void
    {
        File::ensureDirectoryExists($target);
        File::put($target . '/theme.yml', (string) preg_replace('/^label:.*$/m', 'label: ' . Str::headline($name), File::get($source . '/theme.yml'), 1));
        File::put($target . '/look.tsx', str_replace("from '../../../", "from '" . HostFrontend::PACKAGE . '/', File::get($source . '/look.tsx')));
    }

    /**
     * @return list<string>
     */
    private function projectHints(): array
    {
        return [
            'The look is loaded through `themes: import.meta.glob(\'./fields/themes/**/*.tsx\')` of ' . HostFrontend::SCRIPT . '.',
            'Register the folder once in a service provider of the project (boot()), so the server knows the theme:',
            '  app(\Noerd\Services\ThemeRegistryService::class)->registerPath(base_path(\'' . HostFrontend::THEMES . '\'), 100);',
        ];
    }

    /**
     * @return list<string>
     */
    private function moduleHints(string $module): array
    {
        return [
            "Register the folder in bootModule() of the service provider of [{$module}], so the server knows the theme:",
            '  app(\Noerd\Services\ThemeRegistryService::class)->registerPath(__DIR__ . \'/../../' . self::MODULE_FOLDER . '\');',
            'and its look in ' . HostFrontend::MODULE_SCRIPT . ':',
            "  api.fields.registerGlob(import.meta.glob('./fields/themes/**/*.tsx'), { prefix: 'noerd' })",
        ];
    }
}

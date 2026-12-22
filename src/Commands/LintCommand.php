<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LogicException;
use Noerd\Dashboard\Dashboard;
use Noerd\Helpers\AppConfigsPath;
use Noerd\Helpers\ModulesPath;
use Noerd\Lint\ChannelStructureLinter;
use Noerd\Lint\ConfigCopyLinter;
use Noerd\Lint\ConfigLinter;
use Noerd\Lint\CustomPageLinter;
use Noerd\Lint\GlobalScopeBypassLinter;
use Noerd\Lint\ResourceDefinitionLinter;
use Noerd\Lint\ResourceLayoutLinter;
use Noerd\Lint\ScreenAccessLinter;
use Noerd\Lint\StaticResourceCallLinter;
use Noerd\Lint\StepLinter;
use Noerd\Lint\TenantLinter;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Services\LinterRegistryService;
use ReflectionClass;
use Throwable;

final class LintCommand extends Command
{
    protected $signature = 'noerd:lint
        {--path=* : Further app-configs directories to check (e.g. a vendor module\'s app-configs)}
        {--project-only : Check the project\'s app-configs only, not the app-configs of the local modules}
        {--strict : Fail on warnings as well}';

    protected $description = 'Check the app-configs YAML for broken field types, routes, picklist providers and columns';

    public function handle(ConfigLinter $configLinter): int
    {
        // The module copies too, or an outdated name comes back with the next noerd:update-{module}.
        $directories = [
            AppConfigsPath::absolute(),
            ...($this->option('project-only') ? [] : (glob(ModulesPath::absolute('*/app-configs'), GLOB_ONLYDIR) ?: [])),
            ...array_map(
                fn(string $path): string => str_starts_with($path, '/') ? $path : base_path($path),
                (array) $this->option('path'),
            ),
        ];

        $issues = [
            ...$this->databaseIssues(),
            ...$configLinter->lint($directories),
            ...app(ResourceLayoutLinter::class)->lint(),
            ...app(ResourceDefinitionLinter::class)->lint(),
            ...app(ScreenAccessLinter::class)->lint(),
            ...app(ChannelStructureLinter::class)->lint(),
            ...app(StepLinter::class)->lint($directories),
            ...$this->screenIssues(),
            ...app(CustomPageLinter::class)->lint(),
            ...app(TenantLinter::class)->lint(),
            ...app(StaticResourceCallLinter::class)->lint(),
            ...app(GlobalScopeBypassLinter::class)->lint(),
            ...app(ConfigCopyLinter::class)->lint(),
            ...app(LinterRegistryService::class)->lint(),
        ];

        if (($escapes = app(ResourceDefinitionLinter::class)->rulesEscapes()) > 0) {
            $this->line("{$escapes} resource field(s) use the rules: escape.");
        }

        if (($changed = app(ConfigCopyLinter::class)->changed()) !== []) {
            $this->line(count($changed) . ' project copies differ from the YAML of their module' . ($this->getOutput()->isVerbose() ? ':' : ' (-v lists them).'));

            foreach ($this->getOutput()->isVerbose() ? $changed : [] as $path) {
                $this->line("  {$path}");
            }
        }

        if (($undefined = $configLinter->undefinedCollections()) !== []) {
            $this->line('Setup collections nothing defines, so their choices are empty until the installation adds the file: ' . implode(', ', $undefined) . '.');
        }

        if ($issues === []) {
            $this->info('No issues found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Severity', 'File', 'Location', 'Message'],
            array_map(fn(array $issue): array => [
                $issue['severity'],
                str_replace(base_path() . '/', '', $issue['file']),
                $issue['location'],
                $issue['message'],
            ], $issues),
        );

        $errors = count(array_filter($issues, fn(array $issue): bool => $issue['severity'] === ConfigLinter::ERROR));
        $warnings = count($issues) - $errors;

        $this->line("{$errors} error(s), {$warnings} warning(s).");

        return $errors > 0 || ($this->option('strict') && $warnings > 0) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Dashboards and custom classes whose YAML lies in no app folder or in several.
     *
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function screenIssues(): array
    {
        $issues = [];

        foreach (app(ResourceDirectory::class)->siblingClasses('Dashboards', Dashboard::class) as $class) {
            try {
                app($class)->yaml();
            } catch (LogicException $exception) {
                $issues[] = [
                    'file' => (string) (new ReflectionClass($class))->getFileName(),
                    'location' => class_basename($class),
                    'severity' => ConfigLinter::ERROR,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        foreach (app(CustomPageDirectoryService::class)->all() as $class) {
            try {
                $custom = app($class);
                $custom->yaml();
                $custom->tools();
            } catch (LogicException $exception) {
                $issues[] = [
                    'file' => (string) (new ReflectionClass($class))->getFileName(),
                    'location' => $class::key(),
                    'severity' => ConfigLinter::ERROR,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        return $issues;
    }

    /**
     * Without a database the checks that read it find nothing, so say that they did not run.
     *
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function databaseIssues(): array
    {
        try {
            DB::connection()->getPdo();

            return [];
        } catch (Throwable $exception) {
            return [[
                'file' => '',
                'location' => 'database',
                'severity' => ConfigLinter::WARNING,
                'message' => 'The database cannot be reached (' . $exception->getMessage() . '): the checks that read it were skipped — tables with a tenant_id whose model lacks NoerdModel, the tenant apps named under `apps:`. Run noerd:lint with the database of the installation.',
            ]];
        }
    }
}

<?php

declare(strict_types=1);

namespace Noerd\Lint;

use Illuminate\Support\Facades\File;
use LogicException;
use Noerd\Data\ScreenAccess;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\StepName;
use Noerd\Http\DialogRoutes;
use Noerd\Resources\Action;
use Noerd\Resources\Definition\DialogFields;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Dialog;
use Noerd\Resources\ResourceContext;
use Noerd\Services\ScreenAccessService;
use ReflectionProperty;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Lints the actions and dialogs of the resources and the YAML entries that name them.
 *
 * @internal
 */
final class StepLinter
{
    public function __construct(private readonly ResourceDirectory $directory) {}

    /**
     * @param  list<string>  $directories  the app-config folders whose YAML is checked
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    public function lint(array $directories = []): array
    {
        return [...$this->classes(), ...$this->confirmations($directories)];
    }

    /**
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function classes(): array
    {
        $issues = [];

        foreach ($this->directory->strangers() as $file => $reason) {
            $issues[] = $this->issue($file, 'class', ConfigLinter::ERROR, $reason);
        }

        foreach ($this->directory->siblingClasses('Dialogs', Action::class) as $class) {
            $issues[] = $this->issue($class, 'class', ConfigLinter::ERROR, 'An action stands in the Dialogs folder: move it to Actions, or make it a Dialog.');
        }

        foreach ($this->directory->siblingClasses('Actions', Dialog::class) as $class) {
            $issues[] = $this->issue($class, 'class', ConfigLinter::ERROR, 'A dialog stands in the Actions folder: move it to Dialogs.');
        }

        foreach ($this->directory->siblingClasses('Actions', Action::class) as $class) {
            if (property_exists($class, 'dialog')) {
                $issues[] = $this->issue($class, '$dialog', ConfigLinter::ERROR, 'An action opens no dialog: make it a Dialog in src/Dialogs with its dialog YAML.');
            }
        }

        foreach ($this->directory->siblingClasses('Dialogs', Dialog::class) as $class) {
            try {
                $dialog = app($class)->yaml();
            } catch (LogicException $exception) {
                $issues[] = $this->issue($class, '$yaml', ConfigLinter::ERROR, $exception->getMessage());

                continue;
            }

            $channel = $this->channelOf($dialog);

            if ($channel === null) {
                $issues[] = $this->issue($class, '$yaml', ConfigLinter::ERROR, sprintf('The dialog [%s] is no YAML of the folder dialogs/ of any app.', $dialog));

                continue;
            }

            if (DialogFields::forDialog($dialog, $channel) === []) {
                $issues[] = $this->issue($class, '$yaml', ConfigLinter::ERROR, sprintf('The dialog [%s] has no field it writes: a step without input is an Action (and asks with $confirm).', $dialog));
            }

            if (app($class)->standsAlone()) {
                array_push($issues, ...$this->standalone($class, $dialog));
            }
        }

        return $issues;
    }

    /**
     * A dialog without a resource: its YAML alone decides who may run it, and a screen needs its route.
     *
     * @param  class-string<Dialog>  $class
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function standalone(string $class, string $dialog): array
    {
        $issues = [];
        $name = $class::name();
        $path = app(ScreenAccessService::class)->pathOf('dialog', $dialog);
        $config = $path === null ? [] : StaticConfigHelper::parseYamlFile($path);

        if (! ScreenAccess::namedIn($config)) {
            $issues[] = $this->issue($path ?? $class, 'apps', ConfigLinter::ERROR, sprintf('The dialog [%s] has no $resource, so its YAML alone decides who may run it: name `apps:` or `access:`.', $name));
        }

        if (StaticConfigHelper::opensOn('dialog', $dialog, ResourceContext::AGENT) === true) {
            $issues[] = $this->issue($path ?? $class, 'channels', ConfigLinter::ERROR, sprintf('The dialog [%s] has no $resource, and no agent registration names it yet: drop `agent` from its channels.', $name));
        }

        if (StaticConfigHelper::opensOn('dialog', $dialog, ResourceContext::SCREEN) === true && DialogRoutes::nameOf($class) === null) {
            $issues[] = $this->issue($class, 'route', ConfigLinter::WARNING, sprintf('The dialog [%s] opens the screen, but no Route::noerd() line serves it: add one with %s::class.', $name, class_basename($class)));
        }

        return $issues;
    }

    /**
     * The first channel the dialog YAML exists on.
     */
    private function channelOf(string $dialog): ?string
    {
        foreach ([ResourceContext::SCREEN, ResourceContext::MCP, ResourceContext::AGENT] as $channel) {
            if (StaticConfigHelper::opensOn('dialog', $dialog, $channel) === true) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $directories
     * @return list<array{file: string, location: string, severity: string, message: string}>
     */
    private function confirmations(array $directories): array
    {
        $issues = [];
        $dialogs = array_map(fn(string $class): string => $class::name(), $this->directory->siblingClasses('Dialogs', Dialog::class));
        $standalone = array_keys($this->directory->standaloneDialogs());
        $actions = array_map(fn(string $class): string => $class::name(), $this->directory->siblingClasses('Actions', Action::class));
        $single = $this->singleRecordSteps();

        foreach ($directories as $directory) {
            foreach (is_dir($directory) ? File::allFiles($directory) : [] as $file) {
                if (! in_array($file->getExtension(), ['yml', 'yaml'], true)) {
                    continue;
                }

                try {
                    $config = Yaml::parseFile($file->getPathname());
                } catch (Throwable) {
                    continue;
                }

                $this->walk(is_array($config) ? $config : [], '', function (string $location, string $severity, string $message) use (&$issues, $file): void {
                    $issues[] = $this->issue($file->getPathname(), $location, $severity, $message);
                }, $dialogs, $actions, $standalone);

                foreach (is_array($config) && is_array($config['bulkActions'] ?? null) ? $config['bulkActions'] : [] as $index => $entry) {
                    $name = is_array($entry) ? (StepName::actionOf($entry) ?? StepName::dialogOf($entry)) : null;

                    if ($name !== null && in_array($name, $single, true)) {
                        $issues[] = $this->issue($file->getPathname(), "bulkActions.{$index}", ConfigLinter::ERROR, sprintf('`%s` runs on one record at a time, so the list refuses it in bulk: set `protected bool $bulk = true;` in its class or move it to the row menu.', $name));
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @param  callable(string, string, string): void  $report
     * @param  list<string>  $dialogs
     * @param  list<string>  $actions
     * @param  list<string>  $standalone  the dialogs without a resource
     */
    private function walk(array $node, string $path, callable $report, array $dialogs, array $actions, array $standalone): void
    {
        $action = StepName::actionOf($node);
        $dialog = StepName::dialogOf($node);

        if ($action !== null && in_array($action, $dialogs, true)) {
            $report(mb_ltrim($path . '.action', '.'), ConfigLinter::ERROR, sprintf('`%s` is a dialog: name it with `dialog: %s`.', $action, $action));
        }

        if ($dialog !== null && in_array($dialog, $actions, true)) {
            $report(mb_ltrim($path . '.dialog', '.'), ConfigLinter::ERROR, sprintf('`%s` is an action, it opens no dialog: name it with `action: %s`.', $dialog, $dialog));
        }

        if ($dialog !== null && in_array($dialog, $standalone, true)) {
            $report(mb_ltrim($path . '.dialog', '.'), ConfigLinter::ERROR, sprintf('`%s` is a dialog without a resource, which no resource serves: open it by the route of its Route::noerd() line (`route:`).', $dialog));
        }

        if (($action !== null || $dialog !== null) && array_key_exists('confirm', $node)) {
            $report(mb_ltrim($path . '.confirm', '.'), ConfigLinter::WARNING, 'An entry naming an action or a dialog asks what its class says: move the question into its $confirm and drop `confirm:` here.');
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $this->walk($child, $path . '.' . $key, $report, $dialogs, $actions, $standalone);
            }
        }
    }

    /**
     * The names of the actions and dialogs on a record whose class does not set `$bulk`.
     *
     * @return list<string>
     */
    private function singleRecordSteps(): array
    {
        $names = [];

        foreach ([...$this->directory->siblingClasses('Actions', Action::class), ...$this->directory->siblingClasses('Dialogs', Dialog::class)] as $class) {
            try {
                if ((new ReflectionProperty($class, 'bulk'))->getDefaultValue() !== true && app($class)->needsRecord()) {
                    $names[] = $class::name();
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $names;
    }

    /**
     * @return array{file: string, location: string, severity: string, message: string}
     */
    private function issue(string $file, string $location, string $severity, string $message): array
    {
        return ['file' => $file, 'location' => $location, 'severity' => $severity, 'message' => $message];
    }
}

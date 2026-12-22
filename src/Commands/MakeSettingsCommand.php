<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\GeneratesResourceFiles;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Settings\Settings;

final class MakeSettingsCommand extends Command
{
    use GeneratesResourceFiles;

    protected $signature = 'noerd:make-settings
        {model : The model holding the settings, one row per tenant (e.g. CustomerSettings)}
        {--app= : App the settings belong to}
        {--with-class : Also write a settings class, for rules or steps the YAML cannot state}';

    protected $description = 'Generate a settings page: its YAML, its page and its Route::noerd() line';

    public function handle(): int
    {
        $name = (string) $this->argument('model');
        $model = class_exists($name) ? $name : $this->resolveModelClass($name);

        if ($model === null || ! is_subclass_of($model, TenantSingletonContract::class)) {
            $this->error("[{$this->argument('model')}] is no model implementing TenantSingletonContract: write the model and its migration first.");

            return self::FAILURE;
        }

        $result = $this->initializeFromModel($model);
        if ($result !== self::SUCCESS) {
            return $result;
        }

        $result = $this->selectApp($this->option('app'));
        if ($result !== self::SUCCESS) {
            return $result;
        }

        if ($this->readColumns() !== self::SUCCESS) {
            return self::FAILURE;
        }

        return $this->generate(function () use ($model): void {
            $yaml = Str::kebab(class_basename($model));
            $definition = $this->option('with-class')
                ? $this->classTarget('Settings', class_basename($model) . 'Definition', [Settings::class, $model])
                : null;

            $this->writeYaml("settings/{$yaml}.yml", $this->settingsYaml($yaml));
            $this->writeStubs([$this->pagePath(Str::studly($yaml)) => 'pages/settings.stub'], []);

            if ($definition !== null) {
                $this->writeStubs([$definition['path'] => 'settings.stub'], [...$definition['replacements'], '{{ModelShort}}' => class_basename($model)]);
            }

            $this->reportPageRegistration();
            $this->entity = 'settings';
            $this->addPageRoute($definition['class'] ?? $model);
            $this->addPageNavigation();
        });
    }

    private function settingsYaml(string $yaml): string
    {
        return implode("\n", [
            'title: ' . Str::headline($yaml),
            ...$this->accessLines(),
            'channels:',
            '  - screen',
            '  - mcp',
            ...$this->fieldLines(),
            '',
        ]);
    }
}

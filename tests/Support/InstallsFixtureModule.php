<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Noerd\Commands\Concerns\HasModuleInstallation;
use Noerd\Models\NoerdApp;
use Symfony\Component\Yaml\Yaml;

/**
 * The install command of a made-up tenant app whose module root is `tests-tmp/module`.
 */
trait InstallsFixtureModule
{
    use HasModuleInstallation;

    /**
     * Write the navigation the module ships and remove what an installation published.
     */
    public function shipModule(): void
    {
        File::ensureDirectoryExists($this->getSourceDir());
        File::put($this->getSourceDir() . '/navigation.yml', Yaml::dump([
            ['name' => $this->getModuleKey(), 'title' => $this->getModuleName(), 'route' => $this->getAppRoute()],
        ]));
        File::deleteDirectory(appConfigsPath($this->getModuleKey()));
    }

    public function registerApp(): NoerdApp
    {
        return ensureTenantApp($this->getModuleKey(), ['title' => $this->getModuleName(), 'icon' => $this->getAppIcon()]);
    }

    protected function getModuleName(): string
    {
        return Str::headline($this->getModuleKey());
    }

    protected function getAppIcon(): string
    {
        return 'noerd::icons.app';
    }

    protected function getAppRoute(): string
    {
        return $this->getModuleKey();
    }

    protected function getSourceDir(): string
    {
        return base_path('tests-tmp/module/app-configs/' . $this->getModuleKey());
    }

    protected function boostUpdateAvailable(): bool
    {
        return true;
    }

    protected function boostPackageInstalled(string $name): bool
    {
        return true;
    }

    protected function runBoostUpdate(): void {}
}

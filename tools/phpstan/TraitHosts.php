<?php

declare(strict_types=1);

namespace Noerd\Tools\PHPStan;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Noerd\Commands\Concerns\HasModuleInstallation;
use Noerd\Testing\Concerns\CreatesSetupUser;
use Noerd\Traits\CreatesInItsTenant;
use Noerd\Traits\GuardedByObjectPermission;

/*
 | PHPStan analyses a trait only through a class that uses it, and these
 | traits are used by modules and tests, which PHPStan never sees. These
 | hosts give each of them one analysed user. Development only — not
 | autoloaded, not shipped (.gitattributes).
 */

final class GuardedModelHost extends Model
{
    use GuardedByObjectPermission;
}

/**
 * @extends Factory<GuardedModelHost>
 */
final class TenantFactoryHost extends Factory
{
    use CreatesInItsTenant;

    protected $model = GuardedModelHost::class;

    public function definition(): array
    {
        return [];
    }
}

final class ModuleInstallCommandHost extends Command
{
    use HasModuleInstallation;

    protected function getModuleName(): string
    {
        return '';
    }

    protected function getModuleKey(): string
    {
        return '';
    }

    protected function getDefaultAppTitle(): string
    {
        return '';
    }

    protected function getAppIcon(): string
    {
        return '';
    }

    protected function getAppRoute(): string
    {
        return '';
    }

    protected function getSourceDir(): string
    {
        return '';
    }

    protected function getModuleRoot(): string
    {
        return '';
    }
}

final class SetupUserTestHost
{
    use CreatesSetupUser;
}

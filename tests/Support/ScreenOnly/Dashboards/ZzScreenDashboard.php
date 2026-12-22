<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dashboards;

use Illuminate\Http\Request;
use Noerd\Dashboard\Dashboard;
use Noerd\Dashboard\DashboardCard;
use Noerd\Dashboard\DashboardSection;

final class ZzScreenDashboard extends Dashboard
{
    protected ?string $yaml = 'zzscreen::zz-screen-dashboard';

    public function sections(Request $request): array
    {
        return [DashboardSection::make('Items', [DashboardCard::make('Open')->value('3')])];
    }

    public function props(Request $request): array
    {
        return ['intro' => 'Hello'];
    }
}

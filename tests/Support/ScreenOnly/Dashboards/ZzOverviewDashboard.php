<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\ScreenOnly\Dashboards;

use Illuminate\Http\Request;
use Noerd\Dashboard\Dashboard;
use Noerd\Dashboard\DashboardCard;
use Noerd\Dashboard\DashboardSection;

/**
 * A start page with every kind of card.
 */
final class ZzOverviewDashboard extends Dashboard
{
    protected ?string $yaml = 'zzscreen::zz-overview-dashboard';

    public function sections(Request $request): array
    {
        return [
            DashboardSection::make('Sales', [
                DashboardCard::make('Things')->icon('users')->route('zz.things', ['state' => 'open'])->value(fn(): int => 1234),
                DashboardCard::make('New Thing')->modal('zz.thing.detail'),
                DashboardCard::make('Manual')->external('https://example.com/manual')->value('12 %'),
                DashboardCard::make('Open Amount')->value('€ 38,50')->accent(),
                DashboardCard::make('Of another module')->route('zz.not-installed'),
            ]),
            DashboardSection::make('Nothing installed', [
                DashboardCard::make('Gone')->route('zz.not-installed'),
            ]),
        ];
    }

    public function props(Request $request): array
    {
        return ['extra' => 'more'];
    }
}

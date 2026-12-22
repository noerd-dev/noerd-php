<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\Dashboard\DashboardCard;
use Noerd\Dashboard\DashboardCardValue;
use Noerd\Enums\Profile;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Http\ResourceRoutes;
use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Tests\Support\ScreenOnly\Dashboards\ZzOverviewDashboard;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $config
 */
function zzOverviewYaml(array $config = []): void
{
    writeScreenYaml('zzscreen::zz-overview-dashboard', ['title' => 'Zz Overview', 'apps' => ['ZZSCREEN'], ...$config], 'dashboard');
    StaticConfigHelper::flushRuntimeCaches();
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
});

afterEach(function (): void {
    File::deleteDirectory(appConfigsPath('zzscreen'));
    StaticConfigHelper::flushRuntimeCaches();
});

describe('the dashboard of an app', function (): void {
    beforeEach(function (): void {
        zzOverviewYaml();
        app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\ScreenOnly\\Resources');
        Route::middleware('noerd')->group(function (): void {
            Route::noerd('zz-dashboard', ZzOverviewDashboard::class)->name('zz');
            Route::get('zz-things', fn() => '')->name('zz.things');
            Route::get('zz-thing/create', fn() => '')->name('zz.thing.create');
            Route::get('zz-thing/{modelId}', fn() => '')->name('zz.thing.detail');
        });
        Route::getRoutes()->refreshNameLookups();
    });

    it('exists only while its YAML names the screen', function (): void {
        expect(ResourceRoutes::opens('zz'))->toBeTrue();

        zzOverviewYaml(['channels' => ['mcp']]);

        $this->get('/zz-dashboard')->assertNotFound();
        expect(ResourceRoutes::opens('zz'))->toBeFalse();
    });

    it('leaves out what leads to a new record the person may not create', function (): void {
        actingAsNoerdUserForApp('ZZSCREEN', profile: Profile::Admin);
        zzOverviewYaml(['sections' => [[
            'title' => 'Zz',
            'actions' => [['label' => 'New', 'route' => 'noerd.languages.create'], ['label' => 'All', 'route' => 'noerd.languages.index']],
            'cards' => [['title' => 'New', 'route' => 'noerd.languages.create'], ['title' => 'All', 'route' => 'noerd.languages.index']],
        ]]]);
        $offered = function (): array {
            $section = $this->get('/zz-dashboard')->assertOk()->inertiaProps('dashboard.sections.0');

            return [array_column($section['actions'], 'label'), array_column($section['cards'], 'title')];
        };

        expect($offered())->toBe([['New', 'All'], ['New', 'All']]);

        allowOnlyReading();

        expect($offered())->toBe([['All'], ['All']]);
    });

    it('shows the cards of its YAML first, the ones of its class below the same heading', function (): void {
        $admin = actingAsNoerdUserForApp('ZZSCREEN', profile: Profile::Admin);
        $card = fn(string $title, array $more = []): array => ['title' => $title, 'route' => 'zz.things', ...$more];
        zzOverviewYaml(['sections' => [
            ['title' => 'Sales', 'cards' => [
                $card('Languages', ['count' => ['resource' => 'noerd_language']]),
                $card('Mine', ['arguments' => ['user' => '$userId'], 'in' => 'modal']),
                $card('None', ['count' => ['resource' => 'zz_screen_item'], 'hideWhenEmpty' => true]),
                ['title' => 'Elsewhere', 'route' => 'zz.not-installed'],
            ]],
        ]]);

        $this->get('/zz-dashboard')->assertInertia(fn(AssertableInertia $page) => $page
            ->has('dashboard.sections', 1)
            ->where('dashboard.sections.0.cards', fn($cards): bool => collect($cards)->pluck('title')->take(3)->all() === ['Languages', 'Mine', 'Things'])
            ->where('dashboard.sections.0.cards.0.value', (string) NoerdLanguage::query()->count())
            ->where('dashboard.sections.0.cards.1.link', ['url' => "/zz-things?user={$admin->id}", 'modal' => true, 'newTab' => false]));
    });

    it('shows the text and the buttons of a section, with or without cards', function (): void {
        zzOverviewYaml(['sections' => [
            ['title' => 'Welcome', 'text' => 'What this app does.', 'actions' => [
                ['label' => 'New Thing', 'icon' => 'plus', 'route' => 'zz.thing.create'],
                ['label' => 'All', 'route' => 'zz.things', 'in' => 'page', 'style' => 'secondary'],
                ['label' => 'Elsewhere', 'route' => 'zz.not-installed'],
            ]],
            ['title' => 'Sales', 'text' => 'Above the cards of the class.'],
            ['title' => 'Nothing to show'],
        ]]);

        $this->get('/zz-dashboard')->assertInertia(fn(AssertableInertia $page) => $page
            ->has('dashboard.sections', 2)
            ->where('dashboard.sections.0', [
                'title' => 'Welcome',
                'text' => 'What this app does.',
                'actions' => [
                    ['label' => 'New Thing', 'icon' => 'plus', 'style' => 'primary', 'link' => ['url' => '/zz-thing/create', 'modal' => true, 'newTab' => false]],
                    ['label' => 'All', 'icon' => null, 'style' => 'secondary', 'link' => ['url' => '/zz-things', 'modal' => false, 'newTab' => false]],
                ],
                'cards' => [],
            ])
            ->where('dashboard.sections.1.text', 'Above the cards of the class.')
            ->has('dashboard.sections.1.cards', 4));
    });

    it('shows a card with its figure, icon and link, and leaves out one of a module that is not installed', function (): void {
        $this->get('/zz-dashboard')
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzscreen/ZzOverviewDashboard')
                ->where('screen', 'dashboard')
                ->where('dashboard.title', 'Zz Overview')
                ->where('extra', 'more')
                ->has('dashboard.sections', 1)
                ->where('dashboard.sections.0.title', 'Sales')
                ->has('dashboard.sections.0.cards', 4)
                ->where('dashboard.sections.0.cards.0', [
                    'title' => 'Things',
                    'icon' => 'users',
                    'image' => null,
                    'value' => DashboardCardValue::format(1234),
                    'accent' => false,
                    'link' => ['url' => '/zz-things?state=open', 'modal' => false, 'newTab' => false],
                ])
                ->where('dashboard.sections.0.cards.1.link', ['url' => '/zz-thing/create', 'modal' => true, 'newTab' => false])
                ->where('dashboard.sections.0.cards.2.link', ['url' => 'https://example.com/manual', 'modal' => false, 'newTab' => true])
                ->where('dashboard.sections.0.cards.2.value', '12 %')
                ->where('dashboard.sections.0.cards.3.link', null)
                ->where('dashboard.sections.0.cards.3.value', '€ 38,50')
                ->where('dashboard.sections.0.cards.3.accent', true));
    });
});

describe('the value of a card', function (): void {
    it('shows a number as a count and a string as it is', function (): void {
        expect(DashboardCardValue::format(null))->toBeNull()
            ->and(DashboardCardValue::format('12.00'))->toBe(DashboardCardValue::format(12))
            ->and(DashboardCardValue::format(12))->toBe('12')
            ->and(DashboardCardValue::format('€ 38,50'))->toBe('€ 38,50')
            ->and(DashboardCardValue::format(['no', 'value']))->toBeNull();
    });

    it('hands a closure the tenant the person works in, and shows no figure without one', function (): void {
        $tenantId = TenantHelper::requireTenantId();
        $card = DashboardCard::make('Things')->value(fn(): string => 'tenant ' . TenantHelper::requireTenantId());

        expect($card->toArray()['value'])->toBe("tenant {$tenantId}");

        auth()->guard(NoerdAuth::guardName())->logout();

        expect($card->toArray()['value'])->toBeNull();
    });

    it('leaves a card out while it has nothing to show, when asked to', function (mixed $figure): void {
        expect(DashboardCard::make('Tasks')->value($figure)->toArray())->not->toBeNull()
            ->and(DashboardCard::make('Tasks')->value($figure)->hideWhenEmpty()->toArray())->toBeNull()
            ->and(DashboardCard::make('Tasks')->value(fn(): mixed => $figure)->hideWhenEmpty()->toArray())->toBeNull();
    })->with([
        'no figure' => [null],
        'zero' => [0],
        'zero as a string' => ['0.00'],
        'an empty string' => [''],
    ]);

    it('shows a card that hides when empty once it has a figure, set off when its closure says so', function (): void {
        $card = DashboardCard::make('Tasks')->value(fn(): int => 3)->hideWhenEmpty()->accent(fn(): bool => TenantHelper::requireTenantId() > 0);

        expect($card->toArray())->toMatchArray(['value' => '3', 'accent' => true]);
    });
});

<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\AdminLanguages;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->langPath = sys_get_temp_dir() . '/zz-noerd-lang-' . getmypid();
    File::ensureDirectoryExists($this->langPath);
    $this->app->useLangPath($this->langPath);
});

afterEach(fn() => File::deleteDirectory($this->langPath));

it('offers English and the translations of the core', function (): void {
    expect(AdminLanguages::available())->toMatchArray(['en' => 'English', 'de' => 'Deutsch', 'es' => 'Español', 'fr' => 'Français'])
        ->not->toHaveKey('it');
});

it('offers a translation of the project, but no other JSON file', function (): void {
    File::put($this->langPath . '/it.json', '{}');
    File::put($this->langPath . '/no-language-file.json', '{}');

    expect(AdminLanguages::available())->toHaveKey('it', 'Italiano')->not->toHaveKey('no-language-file');
});

it('offers a language the tenant holds although it has no translation', function (): void {
    $tenant = NoerdTenant::factory()->create();
    addTenantLanguage($tenant->id, 'pt');

    expect(inTenant($tenant, AdminLanguages::options(...)))->toHaveKeys(['en', 'de', 'pt'])
        ->and(AdminLanguages::available())->not->toHaveKey('pt');
});

it('refuses to give a language an unusable code', function (string $code): void {
    $tenant = NoerdTenant::factory()->create();
    addTenantLanguage($tenant->id, 'de');
    $french = addTenantLanguage($tenant->id, 'fr');

    inTenant($tenant, function () use ($french, $code): void {
        expect(fn() => app(NoerdLanguageResource::class)->performUpdate($french, ['code' => $code]))->toThrow(ValidationException::class)
            ->and(NoerdLanguage::query()->findOrFail($french->id)->code)->toBe('fr');
    });
})->with([
    'markup' => '"><script>',
    'a code the tenant has' => 'de',
    'a language without translation' => 'pt',
]);

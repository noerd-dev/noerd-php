<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Models\NoerdCollection;
use Noerd\Models\NoerdCollectionEntry;
use Noerd\Models\NoerdTenant;
use Noerd\Services\DefaultCountriesService;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return Builder<NoerdCollectionEntry>
 */
function zzTenantCountries(NoerdTenant $tenant): Builder
{
    $collection = NoerdCollection::query()->ofTenant($tenant->id)->where('collection_key', 'COUNTRIES')->sole();

    return NoerdCollectionEntry::query()->ofTenant($tenant->id)->where('collection_id', $collection->id);
}

it('gives a new tenant the default countries with their ISO codes', function (): void {
    $entries = zzTenantCountries(NoerdTenant::factory()->create())->get();

    expect($entries)->toHaveCount(count(DefaultCountriesService::COUNTRIES))
        ->and($entries->pluck('data.name', 'data.code')->get('DE'))->toEqual(['de' => 'Deutschland', 'en' => 'Germany']);
});

it('adds no country twice and keeps the name a tenant gave it', function (): void {
    $tenant = NoerdTenant::factory()->create();
    $germany = zzTenantCountries($tenant)->where('data->code', 'DE')->sole();
    $germany->update(['data' => ['name' => ['de' => 'BRD', 'en' => 'FRG'], 'code' => 'DE']]);

    DefaultCountriesService::ensureForTenant($tenant->id);

    expect(zzTenantCountries($tenant)->count())->toBe(count(DefaultCountriesService::COUNTRIES))
        ->and(zzTenantCountries($tenant)->where('data->code', 'DE')->sole()->data['name'])->toEqual(['de' => 'BRD', 'en' => 'FRG']);
});

it('recognizes a country somebody entered under one of its names', function (array $name): void {
    $tenant = NoerdTenant::factory()->create();
    $entries = fn(): Builder => zzTenantCountries($tenant);
    $entries()->where('data->code', 'DE')->sole()->update(['data' => ['name' => $name]]);

    DefaultCountriesService::ensureForTenant($tenant->id);

    expect($entries()->count())->toBe(count(DefaultCountriesService::COUNTRIES))
        ->and($entries()->get()->filter(fn(NoerdCollectionEntry $entry): bool => count($entry->data) === 2 && $entry->data['name'] === $name && $entry->data['code'] === 'DE'))->toHaveCount(1);
})->with(['English alone' => [['en' => 'Germany']], 'German alone' => [['de' => 'Deutschland']]]);

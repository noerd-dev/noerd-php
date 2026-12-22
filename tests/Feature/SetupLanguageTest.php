<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Noerd\Exceptions\DeletionBlockedException;
use Noerd\Helpers\AdminLanguages;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Testing\Concerns\CreatesSetupUser;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesSetupUser::class);

beforeEach(function (): void {
    ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithSetupAccess();

    $this->actingAs($this->user);
});

it('starts a tenant in English only', function (): void {
    expect(NoerdLanguage::query()->pluck('is_default', 'code')->all())->toBe(['en' => true]);
});

it('lists the active languages, the default one first', function (): void {
    addTenantLanguage($this->tenant->id, 'fr')->update(['is_active' => false]);
    addTenantLanguage($this->tenant->id, 'de')->update(['is_default' => true, 'sort_order' => 9]);

    expect(NoerdLanguage::active()->pluck('code')->all())->toBe(['de', 'en'])
        ->and(NoerdLanguage::activeCodes())->toBe(['de', 'en'])
        ->and(NoerdLanguage::defaultCode())->toBe('de');
});

it('offers active languages to choose from once there are two', function (): void {
    expect(NoerdLanguage::activeOptions())->toBe([]);

    addTenantLanguage($this->tenant->id, 'de');

    expect(NoerdLanguage::activeOptions())->toBe(['en' => 'English', 'de' => 'Deutsch']);
});

it('keeps exactly one default language per tenant', function (): void {
    $german = addTenantLanguage($this->tenant->id, 'de');
    $defaults = fn(): array => NoerdLanguage::query()->where('is_default', true)->pluck('code')->all();
    $otherTenant = NoerdTenant::factory()->create();

    $german->update(['is_default' => true]);
    expect($defaults())->toBe(['de'])
        ->and(NoerdLanguage::query()->ofTenant($otherTenant->id)->where('is_default', true)->pluck('code')->all())->toBe(['en']);

    $german->update(['is_default' => false, 'is_active' => false]);
    expect($defaults())->toBe(['en']);
});

it('never deletes the default language', function (): void {
    $english = NoerdLanguage::query()->where('code', 'en')->sole();

    expect(fn() => $english->delete())->toThrow(DeletionBlockedException::class, 'The default language cannot be deleted.')
        ->and($english->fresh()->is_default)->toBeTrue();
});

it('adds only a translated language the tenant does not have', function (string $channel): void {
    writeScreenYaml('setup::setup-language-detail', ['access' => 'admin', 'fields' => [
        ['field' => 'code', 'type' => 'select', 'options' => ['picklist' => AdminLanguages::PICKLIST]],
        ['field' => 'name', 'type' => 'text'],
    ]], 'detail');
    $context = new ResourceContext((int) $this->tenant->id, $channel, user: $this->user);
    $add = fn(string $code) => app(ResourceGateway::class)->create('noerd_language', $context, ['code' => $code, 'name' => 'Zz']);

    expect($add('de')->code)->toBe('de')
        ->and(fn() => $add('de'))->toThrow(ValidationException::class)
        ->and(fn() => $add('zz'))->toThrow(ValidationException::class);
})->with([
    'on the screen' => ResourceContext::SCREEN,
    'over MCP' => ResourceContext::MCP,
]);

it('fills in an emptied sort order of a new language and refuses to empty a stored one', function (): void {
    writeScreenYaml('setup::setup-language-detail', ['access' => 'admin', 'fields' => [
        ['field' => 'code', 'type' => 'select', 'options' => ['picklist' => AdminLanguages::PICKLIST]],
        ['field' => 'name', 'type' => 'text'],
        ['field' => 'sort_order', 'type' => 'number'],
    ]], 'detail');
    $context = new ResourceContext((int) $this->tenant->id, ResourceContext::SCREEN, user: $this->user);
    $highest = (int) NoerdLanguage::max('sort_order');

    $language = app(ResourceGateway::class)->create('noerd_language', $context, ['code' => 'de', 'name' => 'Deutsch', 'sort_order' => '']);

    expect($language->refresh()->sort_order)->toBe($highest + 1)
        ->and(fn() => app(ResourceGateway::class)->update('noerd_language', $context, $language->id, ['sort_order' => '']))
        ->toThrow(ValidationException::class);
});

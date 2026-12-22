<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Contracts\TenantSingletonContract;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdSettings;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ResourceContext;
use Noerd\Services\PicklistRegistryService;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsGateway;
use Noerd\Settings\SettingsRegistry;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;
use Noerd\Traits\TenantSingleton;

uses(TestCase::class, RefreshDatabase::class);

class ZzFormSettings extends Settings
{
    /** @var array<string, mixed> */
    public static array $layout = [];

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function layout(): array
    {
        return self::$layout;
    }
}

class ZzUpperCurrencySettings extends Settings
{
    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function rules(): array
    {
        return ['currency' => ['size:3']];
    }

    public function layout(): array
    {
        return ['fields' => [
            ['field' => 'currency', 'type' => 'text', 'required' => true],
            ['field' => 'locale', 'type' => 'text', 'readOnly' => true],
        ]];
    }

    public function save(array $values): void
    {
        $values['currency'] = mb_strtoupper((string) $values['currency']);

        parent::save($values);
    }
}

class ZzColumnSettings extends Settings
{
    /** @var array<string, mixed>|null */
    public static ?array $saved = null;

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function load(): array
    {
        return ['currency' => 'CHF', 'limits' => ['first' => 1, 'second' => 2]];
    }

    public function layout(): array
    {
        return ['fields' => [
            ['field' => 'currency', 'type' => 'text'],
            ['field' => 'limits.first', 'type' => 'number'],
            ['field' => 'limits.second', 'type' => 'number'],
        ]];
    }

    public function save(array $values): void
    {
        self::$saved = $values;

        if ($values === []) {
            parent::save($values);
        }
    }
}

class ZzDatedSettingsModel extends Model implements TenantSingletonContract
{
    use NoerdModel;
    use TenantSingleton;

    protected $table = 'zz_dated_settings';

    protected $guarded = [];

    protected $casts = ['starts_on' => 'date', 'opens_at' => 'datetime'];
}

class ZzDatedSettings extends Settings
{
    public function model(): string
    {
        return ZzDatedSettingsModel::class;
    }

    public function load(): array
    {
        $values = parent::load();
        $values['note'] ??= 'Shown';

        return $values;
    }

    public function layout(): array
    {
        return ['fields' => [
            ['field' => 'starts_on', 'type' => 'date'],
            ['field' => 'opens_at', 'type' => 'datetime'],
            ['field' => 'note', 'type' => 'text'],
        ]];
    }
}

class ZzTenantRuleSettings extends Settings
{
    public static ?int $ruledIn = null;

    public function model(): string
    {
        return NoerdSettings::class;
    }

    public function rules(): array
    {
        self::$ruledIn = TenantHelper::currentTenantId();

        return [];
    }

    public function layout(): array
    {
        return ['fields' => [['field' => 'currency', 'type' => 'text']]];
    }
}

class ZzYamlChannelSettings extends Settings
{
    protected ?string $yaml = 'zzchannels::zz-open-settings';

    public function model(): string
    {
        return NoerdSettings::class;
    }
}

function zzDatedSettings(): void
{
    Schema::create('zz_dated_settings', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id')->unique();
        $table->date('starts_on')->nullable();
        $table->dateTime('opens_at')->nullable();
        $table->string('note')->nullable();
        $table->timestamps();
    });
    test()->reopenTransaction();

    app(SettingsRegistry::class)->register('zz-dated', ZzDatedSettings::class);
}

beforeEach(function (): void {
    $this->user = NoerdUser::factory()->withExampleTenant()->create();
    $this->actingAs($this->user);
    $this->tenantId = (int) $this->user->selected_tenant_id;

    $this->settingsRegistry = app(SettingsRegistry::class);
    $this->settingsRegistry->register('zz-form', ZzFormSettings::class);
    $this->settingsRegistry->register('zz-currency', ZzUpperCurrencySettings::class);
    $this->settingsGateway = app(SettingsGateway::class);
    $this->context = ResourceContext::screen();
});

afterEach(function (): void {
    Schema::dropIfExists('zz_dated_settings');
    File::deleteDirectory(appConfigsPath('zzchannels'));
});

describe('gateway', function (): void {
    it('reads the values of the tenant by field name', function (): void {
        NoerdSettings::create(['tenant_id' => $this->tenantId, 'currency' => 'CHF']);

        expect($this->settingsGateway->read('zz-currency', $this->context)['currency'])->toBe('CHF');
    });

    it('stores rich text without markup that runs', function (): void {
        ZzFormSettings::$layout = ['fields' => [['field' => 'default_language', 'type' => 'richText']]];

        $this->settingsGateway->update('zz-form', $this->context, ['default_language' => '<p onclick="x()">a</p><script>x()</script>']);

        expect(NoerdSettings::query()->sole()->default_language)->toBe('<p>a</p>');
    });

    it('keeps a date and a time as they are in the timezone of the application', function (string $timezone): void {
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);
        zzDatedSettings();
        ZzDatedSettingsModel::create(['tenant_id' => $this->tenantId, 'starts_on' => '2026-07-01', 'opens_at' => '2026-07-01 00:30:00']);

        $read = $this->settingsGateway->read('zz-dated', $this->context);

        expect($read['starts_on'])->toBe('2026-07-01')
            ->and($read['opens_at'])->toStartWith('2026-07-01T00:30:00');

        $this->settingsGateway->update('zz-dated', $this->context, ['note' => 'Changed']);
        $this->settingsGateway->update('zz-dated', $this->context, $read);

        $stored = DB::table('zz_dated_settings')->sole();
        expect($stored->starts_on)->toStartWith('2026-07-01')
            ->and($stored->opens_at)->toBe('2026-07-01 00:30:00');
    })->with(['east of UTC' => 'Europe/Berlin', 'west of UTC' => 'America/New_York']);

    it('stores no value the settings only show, unless it was sent', function (): void {
        zzDatedSettings();
        $storedNote = fn(): ?string => DB::table('zz_dated_settings')->sole()->note;

        expect($this->settingsGateway->update('zz-dated', $this->context, ['starts_on' => '2026-07-01'])['note'])->toBe('Shown')
            ->and($storedNote())->toBeNull();

        $this->settingsGateway->update('zz-dated', $this->context, ['note' => 'Sent']);
        expect($storedNote())->toBe('Sent');
    });

    it('runs the rules and the logic of the settings class', function (): void {
        expect(fn() => $this->settingsGateway->update('zz-currency', $this->context, ['currency' => 'EURO']))->toThrow(ValidationException::class)
            ->and($this->settingsGateway->update('zz-currency', $this->context, ['currency' => 'usd'])['currency'])->toBe('USD')
            ->and(NoerdSettings::query()->sole()->currency)->toBe('USD');
    });

    it('takes a value the picklist offers or the stored one', function (): void {
        app(PicklistRegistryService::class)->register('zzCurrencies', fn(): array => ['EUR' => 'Euro']);
        ZzFormSettings::$layout = ['fields' => [
            ['field' => 'currency', 'type' => 'select', 'options' => ['picklist' => 'zzCurrencies']],
            ['field' => 'locale', 'type' => 'text'],
        ]];
        NoerdSettings::create(['tenant_id' => $this->tenantId, 'currency' => 'DKK']);

        expect(fn() => $this->settingsGateway->update('zz-form', $this->context, ['currency' => 'SEK']))->toThrow(ValidationException::class)
            ->and($this->settingsGateway->update('zz-form', $this->context, ['currency' => 'DKK', 'locale' => 'de-DE'])['locale'])->toBe('de-DE')
            ->and($this->settingsGateway->update('zz-form', $this->context, ['currency' => 'EUR'])['currency'])->toBe('EUR');
    });

    it('refuses with the name of the field', function (array $data, string $field): void {
        NoerdSettings::create(['tenant_id' => $this->tenantId, 'currency' => 'CHF', 'locale' => 'de-CH']);

        expect(fn() => $this->settingsGateway->update('zz-currency', $this->context, $data))
            ->toThrow(fn(ValidationException $exception) => expect(array_keys($exception->errors()))->toBe([$field]))
            ->and(NoerdSettings::query()->sole()->currency)->toBe('CHF');
    })->with([
        'an emptied required field' => [['currency' => ''], 'currency'],
        'a changed read-only field' => [['currency' => 'USD', 'locale' => 'fr-FR'], 'locale'],
        'a field the form does not show' => [['currency' => 'USD', 'tenant_id' => 999], 'tenant_id'],
    ]);

    it('lets an unchanged read-only value travel along', function (): void {
        NoerdSettings::create(['tenant_id' => $this->tenantId, 'currency' => 'CHF', 'locale' => 'de-CH']);

        expect($this->settingsGateway->update('zz-currency', $this->context, ['currency' => 'USD', 'locale' => 'de-CH']))
            ->toMatchArray(['currency' => 'USD', 'locale' => 'de-CH']);
    });

    it('hands a save the whole columns of the fields sent and nothing else', function (): void {
        $this->settingsRegistry->register('zz-column', ZzColumnSettings::class);

        $this->settingsGateway->update('zz-column', $this->context, ['limits.second' => 5]);
        expect(ZzColumnSettings::$saved)->toBe(['limits' => ['first' => 1, 'second' => 5]]);

        $this->settingsGateway->update('zz-column', $this->context, []);
        expect(ZzColumnSettings::$saved)->toBe([])
            ->and(NoerdSettings::existsForTenant($this->tenantId))->toBeFalse();
    });

    it('runs the rules in the tenant of the context', function (): void {
        $otherTenant = NoerdTenant::factory()->create();
        $this->user->tenants()->attach($otherTenant->id);
        $this->settingsRegistry->register('zz-tenant-rule', ZzTenantRuleSettings::class);

        $this->settingsGateway->update('zz-tenant-rule', new ResourceContext($otherTenant->id, user: $this->user), ['currency' => 'USD']);

        expect(ZzTenantRuleSettings::$ruledIn)->toBe($otherTenant->id);
    });

    it('describes the fields of the form in the language of the reader', function (): void {
        app()->setLocale('de');
        ZzFormSettings::$layout = [
            'title' => 'Settings',
            'description' => 'Currency',
            'fields' => [
                ['type' => 'block', 'fields' => [
                    ['field' => 'currency', 'type' => 'select', 'label' => 'Currency', 'helpText' => 'Phone', 'required' => true, 'options' => [['value' => 'EUR', 'label' => 'Euro']]],
                ]],
                ['type' => 'spacer', 'field' => 'zz_gap'],
                ['field' => 'locale', 'readOnly' => true],
                ['field' => 'default_language', 'type' => 'select', 'options' => ['collection' => 'zz-languages']],
                ['field' => 'zz_access.api_token'],
                ['field' => 'zz_code', 'type' => 'password'],
            ],
        ];

        expect($this->settingsGateway->describe('zz-form', $this->context))->toBe([
            'key' => 'zz-form',
            'title' => 'Einstellungen',
            'description' => 'Währung',
            'can_update' => true,
            'fields' => [
                ['name' => 'currency', 'label' => 'Währung', 'type' => 'select', 'description' => 'Telefon', 'required' => true, 'options' => [['value' => 'EUR', 'label' => 'Euro']]],
                ['name' => 'locale', 'type' => 'text', 'read_only' => true],
                ['name' => 'default_language', 'type' => 'select', 'collection' => 'zz-languages'],
                ['name' => 'zz_access.api_token', 'type' => 'text', 'write_only' => true],
                ['name' => 'zz_code', 'type' => 'password', 'write_only' => true],
            ],
        ]);
    });

    it('lets a person who may only read look, but not change', function (): void {
        NoerdSettings::create(['tenant_id' => $this->tenantId, 'currency' => 'CHF']);
        allowOnlyReading();

        expect($this->settingsGateway->read('zz-currency', $this->context)['currency'])->toBe('CHF')
            ->and($this->settingsGateway->describe('zz-currency', $this->context)['can_update'])->toBeFalse()
            ->and(fn() => $this->settingsGateway->update('zz-currency', $this->context, ['currency' => 'USD']))->toThrow(AuthorizationException::class);
    });

    it('shows nothing without the read permission on the model', function (): void {
        Gate::define(AccessHelper::OBJECT_READ_GATE, fn(NoerdUser $user, string $modelClass): bool => $modelClass !== NoerdSettings::class);

        expect(fn() => $this->settingsGateway->read('zz-currency', $this->context))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->settingsGateway->describe('zz-currency', $this->context))->toThrow(AuthorizationException::class);
    });

    it('refuses a context without a person and a channel the settings do not open', function (): void {
        expect(fn() => $this->settingsGateway->read('zz-currency', new ResourceContext($this->tenantId)))->toThrow(AuthorizationException::class)
            ->and(fn() => $this->settingsGateway->read('zz-currency', ResourceContext::mcp()))->toThrow(InvalidArgumentException::class);
    });
});

describe('registry', function (): void {
    it('knows settings by their class or by their model alone', function (): void {
        $this->settingsRegistry->register('zz-alone', NoerdSettings::class);

        expect($this->settingsRegistry->get('zz-alone')->model())->toBe(NoerdSettings::class)
            ->and($this->settingsRegistry->get('zz-alone')->layout())->toBe([])
            ->and($this->settingsRegistry->classOf('zz-alone'))->toBeNull()
            ->and($this->settingsRegistry->classOf('zz-currency'))->toBe(ZzUpperCurrencySettings::class)
            ->and($this->settingsRegistry->keyOf(ZzUpperCurrencySettings::class))->toBe('zz-currency');
    });

    it('refuses a class that is no settings and an unknown key', function (): void {
        expect(fn() => $this->settingsRegistry->register('zz-wrong', NoerdUser::class))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $this->settingsRegistry->get('zz-unknown'))->toThrow(InvalidArgumentException::class, 'no settings [zz-unknown]');
    });

    it('opens the channels the settings YAML names, and the screen alone without a YAML', function (): void {
        $this->settingsRegistry->register('zz-open', ZzYamlChannelSettings::class);
        expect($this->settingsRegistry->get('zz-open')->channels())->toBe([]);

        writeScreenYaml('zzchannels::zz-open-settings', ['channels' => ['screen', 'mcp']], 'settings');
        StaticConfigHelper::flushRuntimeCaches();

        expect($this->settingsRegistry->get('zz-open')->channels())->toBe([ResourceContext::SCREEN, ResourceContext::MCP])
            ->and($this->settingsRegistry->openFor(ResourceContext::MCP))->toContain('zz-open')->not->toContain('zz-currency')
            ->and($this->settingsRegistry->openFor(ResourceContext::AGENT))->not->toContain('zz-open')
            ->and($this->settingsRegistry->get('zz-currency')->channels())->toBe([ResourceContext::SCREEN]);
    });
});

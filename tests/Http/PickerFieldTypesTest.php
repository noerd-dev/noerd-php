<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Helpers\PickManyField;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Services\NullMediaResolverService;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @param  list<array<string, mixed>>  $fields
 * @param  array<string, mixed>  $list
 */
function zzPickerScreens(array $fields, array $list = []): void
{
    test()->writeItemScreens($list, ['fields' => [['field' => 'title', 'type' => 'text', 'required' => true], ...$fields]]);
}

/**
 * A library holding the image 7 and the PDF 8.
 */
function zzPickerLibrary(): MediaResolverContract
{
    return new class implements MediaResolverContract {
        private const FILES = [7 => ['name' => 'flag.png', 'extension' => 'png'], 8 => ['name' => 'letter head.pdf', 'extension' => 'pdf']];

        public function getImageUrl(int $mediaId, string $variant = 'web'): ?string
        {
            return null;
        }

        public function storeUploadedFile(mixed $uploadedFile): int|string|null
        {
            return null;
        }

        public function exists(int $mediaId): bool
        {
            return isset(self::FILES[$mediaId]);
        }

        public function getRelativeUrl(int $mediaId): ?string
        {
            return isset(self::FILES[$mediaId]) ? "/files/{$mediaId}" : null;
        }

        public function file(int $mediaId): ?array
        {
            return self::FILES[$mediaId] ?? null;
        }

        public function getPreviewUrl(int $mediaId): ?string
        {
            return $mediaId === 7 ? '/storage/1/thumb.jpg' : null;
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function isImage(int $mediaId): bool
        {
            return $mediaId === 7;
        }

        public function pickerUrl(?string $kind = 'image'): ?string
        {
            return '/zz-media/picker?kind=' . $kind;
        }
    };
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->routeItems();

    $this->pen = ZzScreenItem::create(['title' => 'Pen']);
    $this->ink = ZzScreenItem::create(['title' => 'Ink']);
});

describe('a file of the media library', function (): void {
    beforeEach(function (): void {
        app()->instance(MediaResolverContract::class, zzPickerLibrary());
        zzPickerScreens([['field' => 'amount', 'label' => 'Letterhead', 'type' => 'mediaFile', 'accept' => 'pdf']]);
    });

    it('is drawn with its name and address next to the picker of its kind', function (): void {
        $this->pen->update(['amount' => 8]);

        expect($this->elementProps("/zz-items/{$this->pen->id}/edit", 'media-file'))->toBe([[
            'available' => true,
            'pickerUrl' => '/zz-media/picker?kind=pdf',
            'file' => ['id' => 8, 'name' => 'letter head.pdf', 'url' => '/files/8', 'preview' => null],
        ]]);
    });

    it('is not there to pick without a library', function (): void {
        app()->instance(MediaResolverContract::class, new NullMediaResolverService());

        expect($this->elementProps("/zz-items/{$this->pen->id}/edit", 'media-file'))->toBe([['available' => false, 'pickerUrl' => null, 'file' => null]]);
    });

    it('is stored only while the library holds it and the field takes its kind', function (array $field, mixed $id, bool $taken): void {
        zzPickerScreens([['field' => 'amount', 'type' => 'mediaFile', ...$field]]);

        $response = $this->put("/zz-items/{$this->pen->id}", ['record' => ['title' => 'Pen', 'amount' => $id]], TestCase::FRAME_WRITE);

        $taken ? $response->assertOk() : $response->assertUnprocessable()->assertJsonValidationErrors('amount');
        expect($this->pen->fresh()->amount)->toBe($taken ? $id : 0);
    })->with([
        'a PDF' => [['accept' => 'pdf'], 8, true],
        'an image for a PDF' => [['accept' => 'pdf'], 7, false],
        'an image' => [['accept' => 'image'], 7, true],
        'a PDF for an image' => [['accept' => 'image'], 8, false],
        'one of the named extensions' => [['extensions' => ['png', 'csv']], 7, true],
        'none of the named extensions' => [['extensions' => ['png', 'csv']], 8, false],
        'a file the library does not hold' => [['accept' => 'pdf'], 99, false],
        'no id' => [['accept' => 'pdf'], '/storage/1/flag.png', false],
    ]);

    it('is picked among the named extensions', function (): void {
        zzPickerScreens([['field' => 'amount', 'type' => 'mediaFile', 'extensions' => ['png', 'csv']]]);

        expect(urldecode($this->elementProps('/zz-items/create', 'media-file')[0]['pickerUrl']))->toEndWith('&extensions=png,csv');
    });

    it('has no picker while it is read-only', function (): void {
        zzPickerScreens([['field' => 'amount', 'type' => 'mediaFile', 'accept' => 'pdf', 'readOnly' => true]]);

        expect($this->elementProps('/zz-items/create', 'media-file')[0]['pickerUrl'])->toBeNull();
    });

    it('may be left empty', function (): void {
        zzPickerScreens([['field' => 'status', 'type' => 'mediaFile', 'accept' => 'pdf']]);

        $this->put("/zz-items/{$this->pen->id}", ['record' => ['title' => 'Pencil', 'status' => '']], TestCase::FRAME_WRITE)->assertOk();

        expect($this->pen->fresh()->title)->toBe('Pencil');
    });

    it('stays with its record when the library does not hold it', function (): void {
        $this->pen->update(['amount' => 55]);

        expect($this->elementProps("/zz-items/{$this->pen->id}/edit", 'media-file')[0]['file'])->toBeNull();
        $this->put("/zz-items/{$this->pen->id}", ['record' => ['title' => 'Pencil', 'amount' => 55]], TestCase::FRAME_WRITE)->assertOk();

        expect($this->pen->fresh()->only(['title', 'amount']))->toBe(['title' => 'Pencil', 'amount' => 55]);
    });
});

describe('several records of a resource', function (): void {
    beforeEach(function (): void {
        zzPickerScreens([['field' => 'plan', 'label' => 'Related', 'type' => 'pickMany', 'resource' => 'zz_screen_item']]);
        $this->foreign = inTenant(NoerdTenant::factory()->create(), fn() => ZzScreenItem::create(['title' => 'Foreign']));
    });

    it('are named by their titles, only those the person may read, next to the list to tick them in', function (): void {
        expect($this->elementProps('/zz-items/create', 'pick-many'))->toBe([['rows' => [], 'pickerUrl' => '/zz-items?select=many', 'titleField' => 'title']]);

        ZzScreenItemResource::$defaults = ['plan' => [$this->ink->id, $this->foreign->id]];

        expect($this->elementProps('/zz-items/create', 'pick-many')[0]['rows'])->toBe([['id' => $this->ink->id, 'title' => 'Ink']]);
    });

    it('are stored by their ids', function (): void {
        $this->post('/zz-items', ['record' => ['title' => 'Cup', 'plan' => [$this->pen->id, (string) $this->ink->id]]], TestCase::FRAME_WRITE)->assertOk();

        // The resource of the fixture writes the keys of what it was handed.
        expect(ZzScreenItem::query()->where('title', 'Cup')->value('status'))->toBe('planned: 0, 1');
    });

    it('are refused as soon as one of them is no record the person may pick', function (array|string $plan): void {
        $this->post('/zz-items', ['record' => ['title' => 'Cup', 'plan' => $plan]], TestCase::FRAME_WRITE)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plan');

        expect(ZzScreenItem::query()->where('title', 'Cup')->exists())->toBeFalse();
    })->with([
        'a record of another tenant' => [fn(): array => [$this->pen->id, $this->foreign->id]],
        'an unknown id' => [['nothing']],
        'no id at all' => [fn(): array => [$this->pen->id, ['id' => $this->ink->id]]],
        'no list' => ['nothing'],
    ]);

    it('are neither named nor taken when the person may not list their resource', function (): void {
        zzPickerScreens([['field' => 'plan', 'type' => 'pickMany', 'resource' => 'noerd_language']]);
        $language = NoerdLanguage::query()->firstOrFail();
        ZzScreenItemResource::$defaults = ['plan' => [$language->id]];

        expect($this->elementProps('/zz-items/create', 'pick-many')[0]['rows'])->toBe([]);
        $this->post('/zz-items', ['record' => ['title' => 'Cup', 'plan' => [$language->id]]], TestCase::FRAME_WRITE)->assertJsonValidationErrors('plan');
    });

    it('stay while they are stored, whoever may read them', function (): void {
        $rules = ['plan' => PickManyField::rules(['resource' => 'zz_screen_item'], storedValue: [$this->foreign->id])];

        expect(Validator::make(['plan' => [(string) $this->foreign->id]], $rules)->passes())->toBeTrue()
            ->and(Validator::make(['plan' => [$this->foreign->id, 999]], $rules)->passes())->toBeFalse();
    });

    it('are picked within the filters of the field, bound to the record as it is saved', function (): void {
        zzPickerScreens(
            [
                ['field' => 'zz_parent_id', 'type' => 'number'],
                ['field' => 'plan', 'type' => 'pickMany', 'resource' => 'zz_screen_item', 'filters' => ['zz_parent_id' => '$zz_parent_id']],
            ],
            ['filters' => [['field' => 'zz_parent_id', 'label' => 'Parent']]],
        );
        $this->ink->forceFill(['zz_parent_id' => $this->pen->id])->save();
        $cap = ZzScreenItem::create(['title' => 'Cap']);

        $this->post('/zz-items', ['record' => ['title' => 'Cup', 'zz_parent_id' => $this->pen->id, 'plan' => [$cap->id]]], TestCase::FRAME_WRITE)
            ->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->post('/zz-items', ['record' => ['title' => 'Cup', 'zz_parent_id' => $this->pen->id, 'plan' => [$this->ink->id]]], TestCase::FRAME_WRITE)->assertOk();

        // An update that does not send the parent is checked with the stored one.
        $this->put("/zz-items/{$this->ink->id}", ['record' => ['plan' => [$cap->id]]], TestCase::FRAME_WRITE)
            ->assertUnprocessable()->assertJsonValidationErrors('plan');
    });

    it('are ticked in a list narrowed by the filters of the field, and in none while it is read-only', function (): void {
        zzPickerScreens([
            ['field' => 'plan', 'type' => 'pickMany', 'resource' => 'zz_screen_item', 'readOnly' => true],
            ['field' => 'status', 'type' => 'pickMany', 'resource' => 'zz_screen_item', 'filters' => ['status' => 'open']],
        ]);

        expect(array_column($this->elementProps('/zz-items/create', 'pick-many'), 'pickerUrl'))->toBe([null, '/zz-items?status=open&select=many']);
    });
});

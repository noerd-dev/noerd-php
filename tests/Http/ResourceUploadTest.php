<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Tests\Support\SetupScreenLayouts;
use Noerd\Tests\TestCase;
use Noerd\Uploads\TemporaryUpload;

uses(TestCase::class, RefreshDatabase::class, SetupScreenLayouts::class);

/**
 * The column `name` stands in for one that holds an image.
 *
 * @param  array<string, mixed>  $limits
 */
function zzImageField(array $limits = []): void
{
    fakeScreenLayout('noerd::setup-language-detail', ['fields' => [
        ['field' => 'code', 'type' => 'text'],
        ['field' => 'name', 'type' => 'image', ...$limits],
    ]]);
}

function zzUploadedImage(UploadedFile $image): string
{
    return test()->post(route('noerd.uploads.store'), ['kind' => 'image', 'files' => [$image]], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('uploads.0.reference');
}

beforeEach(function (): void {
    $this->writeLanguageScreens();
    zzImageField();
    Storage::fake('public');
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-upload-languages', NoerdLanguageResource::class)->name('zz.upload-languages'));
    Route::getRoutes()->refreshNameLookups();

    $user = NoerdUser::factory()->adminUser()->create();
    $this->actingAs($user);
    $this->language = NoerdLanguage::query()->create([
        'tenant_id' => $user->selected_tenant_id, 'code' => 'zz', 'name' => 'Before', 'is_active' => true, 'is_default' => true, 'sort_order' => 1,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory(TemporaryUpload::directory());
});

it('stores an uploaded image when the record is saved, and the record names the stored one', function (): void {
    $reference = zzUploadedImage(UploadedFile::fake()->image('flag.png', 20, 20));

    $this->putJson("/zz-upload-languages/{$this->language->id}", ['record' => ['name' => $reference, 'code' => 'zz']], ['X-Noerd-Frame' => 'modal'])->assertOk();

    expect(Storage::disk('public')->allFiles())->toHaveCount(1)
        ->and($this->language->refresh()->name)->toBe('/storage/' . Storage::disk('public')->allFiles()[0]);
});

it('refuses an uploaded image its field does not take when the record is saved', function (array $limits): void {
    zzImageField($limits);
    $flag = UploadedFile::fake()->image('flag.png', 20, 20);
    $reference = zzUploadedImage(UploadedFile::fake()->createWithContent('flag.png', $flag->getContent() . str_repeat("\0", 20 * 1024)));

    $this->putJson("/zz-upload-languages/{$this->language->id}", ['record' => ['name' => $reference, 'code' => 'zz']], ['X-Noerd-Frame' => 'modal'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    expect($this->language->refresh()->name)->toBe('Before')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'too large' => [['maxSize' => 10]],
    'another kind' => [['accept' => 'jpg']],
]);

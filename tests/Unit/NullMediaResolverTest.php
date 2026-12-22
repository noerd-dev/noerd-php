<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Noerd\Services\NullMediaResolverService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Storage::fake('public');
    $this->nullMediaResolverService = new NullMediaResolverService();
});

it('knows no file and offers no picker', function (): void {
    expect($this->nullMediaResolverService->isAvailable())->toBeFalse()
        ->and($this->nullMediaResolverService->exists(1))->toBeFalse()
        ->and($this->nullMediaResolverService->isImage(1))->toBeFalse()
        ->and($this->nullMediaResolverService->getPreviewUrl(1))->toBeNull()
        ->and($this->nullMediaResolverService->getRelativeUrl(1))->toBeNull()
        ->and($this->nullMediaResolverService->file(1))->toBeNull()
        ->and($this->nullMediaResolverService->getImageUrl(1))->toBeNull()
        ->and($this->nullMediaResolverService->pickerUrl())->toBeNull();
});

it('stores an image under a generated name with the extension of its content', function (): void {
    $url = $this->nullMediaResolverService->storeUploadedFile(UploadedFile::fake()->image('shell.php.jpg'));

    expect($url)->toMatch('#^/storage/uploads/[0-9a-f-]{36}\.jpg$#');
    Storage::disk('public')->assertExists(str_replace('/storage/', '', (string) $url));
});

it('stores nothing else', function (?UploadedFile $file): void {
    expect($this->nullMediaResolverService->storeUploadedFile($file))->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'an SVG' => fn(): UploadedFile => UploadedFile::fake()->create('logo.svg', 1, 'image/svg+xml'),
    'an oversized image' => fn(): UploadedFile => UploadedFile::fake()->create('photo.png', 20 * 1024, 'image/png'),
    'no file' => fn(): ?UploadedFile => null,
]);

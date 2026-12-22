<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdLogin;
use Noerd\Resources\Download;
use Noerd\Services\TemporaryDownloadService;
use Noerd\Tests\TestCase;
use Noerd\Uploads\TemporaryUpload;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZFILES');
    Storage::fake('zz-shared');
    config(['noerd.files.temporary_disk' => 'zz-shared']);
    $this->temporaryDownloadService = app(TemporaryDownloadService::class);
    // The other server is this one with its own folders emptied.
    $this->otherServer = function (): void {
        File::deleteDirectory(TemporaryUpload::directory());
        File::deleteDirectory($this->temporaryDownloadService->directory());
    };
});

afterEach(fn() => ($this->otherServer)());

it('finds an upload another server took, with what a save remembered', function (): void {
    $upload = TemporaryUpload::keep(UploadedFile::fake()->createWithContent('list.csv', 'a;b'));
    ($this->otherServer)();

    $found = TemporaryUpload::fromReference($upload->reference());
    expect($found?->getClientOriginalName())->toBe('list.csv')
        ->and($found->getContent())->toBe('a;b');

    $found->remember(7);
    ($this->otherServer)();
    expect(TemporaryUpload::fromReference($upload->reference())?->stored())->toBe(7);
});

it('finds no upload another server deleted', function (): void {
    $upload = TemporaryUpload::keep(UploadedFile::fake()->createWithContent('list.csv', 'a;b'));
    $copies = collect([$upload->getPathname(), $upload->getPathname() . '.json'])->mapWithKeys(fn(string $path): array => [$path => File::get($path)]);
    $upload->delete();
    $copies->each(fn(string $contents, string $path) => File::put($path, $contents));

    expect(TemporaryUpload::fromReference($upload->reference()))->toBeNull()
        ->and(Storage::disk('zz-shared')->allFiles())->toBe([]);
});

it('serves a file another server kept for download', function (): void {
    $kept = $this->temporaryDownloadService->keep(Download::of('report.txt', 'content'));
    ($this->otherServer)();

    expect($this->get($kept['url'])->assertOk()->streamedContent())->toBe('content');
});

it('prunes old files and sign-ins, and nothing else', function (): void {
    $user = NoerdAuth::user();
    NoerdLogin::query()->delete();
    NoerdLogin::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDays(400)]);
    $login = NoerdLogin::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDays(300)]);
    $this->temporaryDownloadService->keep(Download::of('old.txt', 'old'));

    $this->travel(2)->hours();
    $upload = TemporaryUpload::keep(UploadedFile::fake()->createWithContent('new.csv', 'a'));
    $this->artisan('noerd:prune')->assertSuccessful();

    expect(NoerdLogin::query()->pluck('id')->all())->toBe([$login->id])
        ->and(Storage::disk('zz-shared')->allFiles())->toHaveCount(2)
        ->and($upload->exists())->toBeTrue();
});

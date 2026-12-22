<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Helpers\AppConfigFolders;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->root = storage_path('framework/testing/zz-app-config-folders');
    File::deleteDirectory($this->root);
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

it('creates the folders of an app and puts a .gitkeep into the empty ones', function (): void {
    File::ensureDirectoryExists($this->root . '/zz-app/lists');
    File::put($this->root . '/zz-app/lists/zz-notes-list.yml', "title: Notes\n");

    AppConfigFolders::ensureForApp($this->root . '/zz-app');

    expect(File::exists($this->root . '/zz-app/details/.gitkeep'))->toBeTrue()
        ->and(File::exists($this->root . '/zz-app/settings/.gitkeep'))->toBeTrue()
        ->and(File::exists($this->root . '/zz-app/lists/.gitkeep'))->toBeFalse()
        ->and(File::exists($this->root . '/zz-app/lists/zz-notes-list.yml'))->toBeTrue();
});

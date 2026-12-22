<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->hotFile = storage_path('framework/testing/zz-noerd-hot');
    File::ensureDirectoryExists(dirname($this->hotFile));
    File::put($this->hotFile, 'http://localhost:5173');
});

afterEach(function (): void {
    File::delete($this->hotFile);
});

it('loads the React refresh runtime before the app while the dev server runs', function (): void {
    $this->withVite();
    Vite::useHotFile($this->hotFile);

    $this->get(route('noerd.login'))->assertOk()->assertSeeInOrder(['@react-refresh', 'resources/js/noerd/app.tsx'], false);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Noerd\Repositories\YamlSetupCollectionDefinitionRepository;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;

uses(TestCase::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/zz-noerd-collections-' . getmypid();
    $this->path = $this->root . '/collections';
    File::ensureDirectoryExists($this->path);
    File::put($this->path . '/zz-b.yml', "key: ZZ-B\ntitle: B\nlistTitle: alpha\nfields:\n  - field: name\n");
    File::put($this->path . '/zz-a.yml', "key: ZZ-A\ntitle: A\nlistTitle: Beta\nfields:\n  - field: name\n");
    $this->repository = new YamlSetupCollectionDefinitionRepository($this->path);
});

afterEach(fn() => File::deleteDirectory($this->root));

it('lists the collections by their title and leaves out a broken or empty file', function (): void {
    Exceptions::fake();
    File::put($this->path . '/zz-broken.yml', "key: [\n");
    File::put($this->path . '/zz-empty.yml', '');

    expect($this->repository->all()->pluck('listTitle')->all())->toBe(['alpha', 'Beta'])
        ->and($this->repository->find('zz-broken'))->toBeNull()
        ->and($this->repository->resolveFields('zz-broken'))->toBeNull();

    Exceptions::assertReported(ParseException::class);
});

it('reads no file outside its folder', function (): void {
    File::put($this->root . '/secret.yml', "key: SECRET\nfields: []\n");

    expect($this->repository->exists('../secret'))->toBeFalse()
        ->and($this->repository->find('../secret'))->toBeNull()
        ->and($this->repository->resolveFields('../secret'))->toBeNull()
        ->and($this->repository->exists('zz-a'))->toBeTrue();
});

it('has no collections without its folder', function (): void {
    expect((new YamlSetupCollectionDefinitionRepository($this->path . '/gone'))->all())->toBeEmpty();
});

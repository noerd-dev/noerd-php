<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Noerd\Tests\TestCase;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

/**
 * Answer the questions about the collection and its fields.
 *
 * @param  list<string>  $fields
 */
function zzDescribeCollection(PendingCommand $command, array $fields = ['name']): PendingCommand
{
    $command->expectsQuestion('Title (singular)', 'Zz Kind')
        ->expectsQuestion('List title (plural)', 'Zz Kinds')
        ->expectsQuestion('Description (optional)', 'What it is');

    foreach ($fields as $index => $field) {
        $command->expectsQuestion('Field name', $field)
            ->expectsQuestion('Label (or translation key)', "Label {$field}")
            ->expectsQuestion('Field type', 'text')
            ->expectsQuestion('Span (1-12)', '6')
            ->expectsConfirmation('Add another field?', isset($fields[$index + 1]) ? 'yes' : 'no');
    }

    return $command;
}

beforeEach(function (): void {
    $this->file = appConfigsPath('setup/collections/zz_kinds.yml');
});

afterEach(function (): void {
    File::delete($this->file);
});

it('writes the collection a person describes', function (): void {
    zzDescribeCollection(
        $this->artisan('noerd:make-collection')
            ->expectsQuestion('Collection name (snake_case: the file name, its key in capitals)', 'zz_kinds'),
        ['name', 'code'],
    )->assertSuccessful()->run();

    expect(Yaml::parseFile($this->file))->toBe([
        'key' => 'ZZ_KINDS',
        'title' => 'Zz Kind',
        'listTitle' => 'Zz Kinds',
        'description' => 'What it is',
        'fields' => [
            ['field' => 'name', 'label' => 'Label name', 'type' => 'text', 'span' => 6],
            ['field' => 'code', 'label' => 'Label code', 'type' => 'text', 'span' => 6],
        ],
    ]);
});

it('replaces an existing collection only when the person says so', function (string $answer): void {
    File::ensureDirectoryExists(dirname($this->file));
    File::put($this->file, "key: MINE\n");

    $command = zzDescribeCollection($this->artisan('noerd:make-collection', ['name' => 'zz_kinds']))
        ->expectsConfirmation('File zz_kinds.yml already exists. Overwrite?', $answer);
    ($answer === 'yes' ? $command->assertSuccessful() : $command->assertFailed())->run();

    expect(Yaml::parseFile($this->file)['key'])->toBe($answer === 'yes' ? 'ZZ_KINDS' : 'MINE');
})->with(['no', 'yes']);

it('needs a terminal', function (): void {
    $this->artisan('noerd:make-collection', ['name' => 'zz_kinds', '--no-interaction' => true])
        ->expectsOutputToContain('is an interactive wizard')
        ->assertFailed()
        ->run();

    expect($this->file)->not->toBeFile();
});

it('refuses a name that is no key, typed or passed', function (string $name): void {
    $collections = File::files(appConfigsPath('setup/collections'));

    $this->artisan('noerd:make-collection')
        ->expectsQuestion('Collection name (snake_case: the file name, its key in capitals)', $name)
        ->assertFailed()
        ->run();
    $this->artisan('noerd:make-collection', ['name' => $name])->assertFailed()->run();

    expect(File::files(appConfigsPath('setup/collections')))->toHaveCount(count($collections));
})->with(['one letter' => ['z'], 'capitals and spaces' => ['Zz Kinds'], 'a path' => ['../../zz']]);

it('refuses a field name or a span no form could draw', function (string $field, string $span): void {
    $command = zzDescribeCollection($this->artisan('noerd:make-collection', ['name' => 'zz_kinds']), [])
        ->expectsQuestion('Field name', $field);

    if ($field === 'name') {
        $command->expectsQuestion('Label (or translation key)', 'Name')->expectsQuestion('Field type', 'text')->expectsQuestion('Span (1-12)', $span);
    }

    $command->assertFailed()->run();

    expect($this->file)->not->toBeFile();
})->with(['field name' => ['no name!', '6'], 'span' => ['name', '13']]);

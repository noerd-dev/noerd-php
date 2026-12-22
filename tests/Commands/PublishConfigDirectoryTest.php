<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Noerd\Commands\Concerns\PublishesConfigDirectory;
use Noerd\Tests\TestCase;

uses(TestCase::class);

class ZzPublishConfigDirectoryCommand extends Command
{
    use PublishesConfigDirectory;

    protected $signature = 'test:publish-config-directory {source} {target} {--force} {--quiet-files}';

    public function handle(): int
    {
        $this->publishConfigDirectory($this->argument('source'), $this->argument('target'), quiet: $this->option('quiet-files'));

        return self::SUCCESS;
    }
}

beforeEach(function (): void {
    $this->app[Kernel::class]->registerCommand(new ZzPublishConfigDirectoryCommand());

    $this->folder = storage_path('framework/testing/zz-publish-config-directory');
    $this->target = $this->folder . '/target/lists';
    File::ensureDirectoryExists($this->folder . '/source/lists');
    File::put($this->folder . '/source/lists/zz-a-list.yml', "title: Shipped\n");
    File::put($this->folder . '/source/lists/zz-b-list.yml', "title: Shipped\n");
    // The order of the questions is the order the folder is read in.
    $this->shippedFiles = array_map(fn(SplFileInfo $file): string => $file->getFilename(), iterator_to_array(new FilesystemIterator($this->folder . '/source/lists'), false));

    $this->publish = fn(array $options = []) => $this->artisan('test:publish-config-directory', [
        'source' => $this->folder . '/source',
        'target' => $this->folder . '/target',
        ...$options,
    ]);
    $this->editCopies = function (): void {
        File::ensureDirectoryExists($this->target);
        File::put($this->target . '/zz-a-list.yml', "title: Edited\n");
        File::put($this->target . '/zz-b-list.yml', "title: Edited\n");
    };
    $this->titles = fn(): array => array_map(fn(string $name): string => mb_trim(File::get("{$this->target}/zz-{$name}-list.yml")), ['a', 'b']);
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

it('copies the files and names them', function (): void {
    ($this->publish)()
        ->expectsOutputToContain('Copying: lists/zz-a-list.yml')
        ->assertSuccessful();

    expect(($this->titles)())->toBe(['title: Shipped', 'title: Shipped']);
});

it('overwrites edited files in place with --force', function (): void {
    ($this->editCopies)();

    ($this->publish)(['--force' => true])->assertSuccessful();

    expect(($this->titles)())->toBe(['title: Shipped', 'title: Shipped'])
        ->and(File::files($this->target))->toHaveCount(2);
});

it('asks for every edited file', function (array $answers, array $options, int $replaced): void {
    ($this->editCopies)();
    $command = ($this->publish)($options);

    foreach (array_combine(array_slice($this->shippedFiles, 0, count($answers)), $answers) as $file => $answer) {
        $command->expectsChoice("File already exists: lists/{$file}. What do you want to do?", $answer, ['skip', 'overwrite', 'overwrite-all']);
    }

    $command->assertSuccessful()->run();

    expect(array_keys(($this->titles)(), 'title: Shipped', true))->toHaveCount($replaced);
})->with([
    'skip' => [['skip', 'skip'], [], 0],
    'overwrite' => [['overwrite', 'skip'], [], 1],
    'overwrite all' => [['overwrite-all'], [], 2],
    'quietly' => [['skip', 'skip'], ['--quiet-files' => true], 0],
]);

it('publishes quietly without naming a file', function (): void {
    ($this->publish)(['--quiet-files' => true])
        ->doesntExpectOutputToContain('zz-a-list.yml')
        ->doesntExpectOutputToContain('Created directory')
        ->assertSuccessful();

    expect(($this->titles)())->toBe(['title: Shipped', 'title: Shipped']);
});

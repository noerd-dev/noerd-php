<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\File;
use Noerd\Commands\Concerns\WritesHostAppConfigs;
use Noerd\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

beforeEach(function (): void {
    $this->path = appConfigsPath('profile/navigation.yml');
    $this->shipped = File::get($this->path);
    File::put($this->path, Yaml::dump(['blocks' => [['title' => 'Zz Account', 'entries' => [['title' => 'Zz Profile Entry', 'route' => 'noerd.profile']]]]], 10, 2));
});

afterEach(fn() => File::put($this->path, $this->shipped));

it('lets a module add its entry to the profile navigation, once', function (): void {
    $command = new class extends Command {
        use WritesHostAppConfigs;

        public function addEntry(): void
        {
            $this->ensureProfileNavigation('Zz Account', ['title' => 'Zz Connectors', 'route' => 'zz.connectors', 'icon' => 'link']);
        }
    };
    $command->setLaravel(app());
    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));

    $command->addEntry();
    $command->addEntry();

    expect(array_column(Yaml::parseFile($this->path)['blocks'][0]['entries'], 'route'))->toBe(['noerd.profile', 'zz.connectors']);
});

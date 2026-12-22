<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Helpers\EnvExample;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/zz-env-example');
    $this->envExample = $this->folder . '/.env.example';
    File::ensureDirectoryExists($this->folder);
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

it('reads the prefixed variables of a config with the literal each one defaults to', function (): void {
    File::put($this->folder . '/zz.php', <<<'PHP'
        <?php

        return [
            'prefix' => env('ZZ_PREFIX', 'zz'),
            'enabled' => (bool) env('ZZ_ENABLED', true),
            'off' => env('ZZ_OFF', false),
            'size' => (int) env('ZZ_SIZE', 1024),
            'guard' => env('ZZ_GUARD'),
            'nothing' => env('ZZ_NOTHING', null),
            'computed' => env('ZZ_COMPUTED', config('app.name')),
            'repeated' => env('ZZ_PREFIX', 'other'),
            'foreign' => env('APP_NAME', 'Laravel'),
        ];
        PHP);

    expect(EnvExample::variables($this->folder . '/zz.php', 'ZZ_'))->toBe([
        'ZZ_PREFIX' => 'zz',
        'ZZ_ENABLED' => 'true',
        'ZZ_OFF' => 'false',
        'ZZ_SIZE' => '1024',
        'ZZ_GUARD' => '',
        'ZZ_NOTHING' => '',
        'ZZ_COMPUTED' => '',
    ]);
});

it('creates a missing file and quotes a value a .env cannot hold bare', function (): void {
    $added = EnvExample::addMissing($this->envExample, ['ZZ_NAME' => 'Two words', 'ZZ_PLAIN' => 'x'], 'zz');

    expect($added)->toBe(['ZZ_NAME', 'ZZ_PLAIN'])
        ->and(File::get($this->envExample))->toBe("# zz\nZZ_NAME=\"Two words\"\nZZ_PLAIN=x\n");
});

it('appends below a file that does not end with a line break', function (): void {
    File::put($this->envExample, 'APP_NAME=Laravel');

    EnvExample::addMissing($this->envExample, ['ZZ_PLAIN' => 'x'], 'zz');

    expect(File::get($this->envExample))->toBe("APP_NAME=Laravel\n\n# zz\nZZ_PLAIN=x\n");
});

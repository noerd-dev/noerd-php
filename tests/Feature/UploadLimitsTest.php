<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Noerd\Helpers\UploadLimits;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * The limits of a PHP started with these values: it takes them at no other time.
 *
 * @param  array<string, string>  $ini
 * @return array{files: int, request: int, file: int}
 */
function zzUploadLimits(array $ini): array
{
    $command = [PHP_BINARY];
    foreach ($ini as $key => $value) {
        array_push($command, '-d', "{$key}={$value}");
    }
    $class = UploadLimits::class;
    $file = (new ReflectionClass($class))->getFileName();
    $command[] = '-r';
    $command[] = "require '{$file}'; echo json_encode(['files' => {$class}::maxFilesPerRequest(), 'request' => {$class}::maxBytesPerRequest(), 'file' => {$class}::maxFileBytes()]);";

    return json_decode(Process::run($command)->throw()->output(), true);
}

it('reads the sizes of the php.ini, 0 for no limit', function (): void {
    expect(UploadLimits::bytes('200M'))->toBe(200 * 1024 * 1024)
        ->and(UploadLimits::bytes('8k'))->toBe(8 * 1024)
        ->and(UploadLimits::bytes('1G'))->toBe(1024 * 1024 * 1024)
        ->and(UploadLimits::bytes('1024'))->toBe(1024)
        ->and(UploadLimits::bytes(''))->toBe(0)
        ->and(UploadLimits::bytes('0'))->toBe(0)
        ->and(UploadLimits::bytes('-1'))->toBe(0);
});

it('answers the limits of the server', function (array $ini, array $limits): void {
    expect(zzUploadLimits($ini))->toBe($limits);
})->with([
    'the file is the smaller limit' => [
        ['max_file_uploads' => '7', 'upload_max_filesize' => '3M', 'post_max_size' => '100M'],
        ['files' => 7, 'request' => 95 * 1024 * 1024, 'file' => 3 * 1024 * 1024],
    ],
    'the request is the smaller limit, at least half a megabyte below post_max_size' => [
        ['max_file_uploads' => '20', 'upload_max_filesize' => '64M', 'post_max_size' => '2M'],
        ['files' => 20, 'request' => 1536 * 1024, 'file' => 1536 * 1024],
    ],
    'no limit at all' => [
        ['max_file_uploads' => '0', 'upload_max_filesize' => '0', 'post_max_size' => '0'],
        ['files' => 20, 'request' => 0, 'file' => 0],
    ],
]);

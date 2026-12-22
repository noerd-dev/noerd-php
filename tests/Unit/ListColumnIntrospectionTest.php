<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Noerd\Commands\Concerns\GeneratesResourceFiles;
use Noerd\Helpers\ListColumnIntrospection;
use Noerd\Tests\TestCase;

uses(TestCase::class);

function zzDetailTypeOf(string $dbType): string
{
    $generator = new class (new Filesystem()) extends Command {
        use GeneratesResourceFiles;

        public function detailType(string $dbType): string
        {
            return $this->getDetailType($dbType);
        }
    };

    return $generator->detailType($dbType);
}

it('gives a column of every database its list column type', function (array $dbTypes, ?string $listType): void {
    expect(array_combine($dbTypes, array_map(ListColumnIntrospection::columnType(...), $dbTypes)))
        ->toBe(array_fill_keys($dbTypes, $listType));
})->with([
    'numbers of MySQL' => [['int', 'int(11)', 'INT', 'mediumint', 'smallint unsigned', 'bigint', 'bigint unsigned', 'tinyint', 'tinyint(4)', 'tinyint(3) unsigned', 'tinyint unsigned', 'decimal(10,2)', 'float', 'double'], 'number'],
    'numbers of PostgreSQL' => [['int2', 'int4', 'int8', 'numeric', 'float4', 'float8', 'double precision'], 'number'],
    'numbers of SQLite' => [['integer', 'real'], 'number'],
    'booleans' => [['tinyint(1)', 'tinyint(1) unsigned', 'bool', 'boolean'], 'bool'],
    'dates' => [['date'], 'date'],
    'dates with a time' => [['datetime', 'timestamp', 'timestamp(0) without time zone', 'timestamptz'], 'datetime'],
    'times' => [['time', 'timetz'], 'time'],
    'years and texts' => [['year', 'varchar(255)', 'character varying(255)', 'text'], null],
]);

it('gives a column its field type in a generated form', function (array $dbTypes, string $detailType): void {
    expect(array_combine($dbTypes, array_map(zzDetailTypeOf(...), $dbTypes)))
        ->toBe(array_fill_keys($dbTypes, $detailType));
})->with([
    'numbers' => [['int', 'mediumint', 'int4', 'numeric', 'real', 'tinyint unsigned'], 'number'],
    'a boolean' => [['tinyint(1)'], 'checkbox'],
    'a date' => [['date'], 'date'],
    'a time' => [['time'], 'time'],
    'dates with a time' => [['datetime', 'timestamptz'], 'datetime'],
    'long texts' => [['text', 'longtext'], 'textarea'],
    'short texts' => [['varchar(255)', 'year'], 'text'],
]);

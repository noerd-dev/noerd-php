<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Definition\TableFields;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/**
 * @return array<string, mixed>
 */
function zzColumnSpec(string $type): array
{
    return TableFields::columnSpec(new class extends Model {}, ['name' => 'value', 'type' => $type, 'type_name' => explode('(', $type)[0]]);
}

it('types a column of the table', function (string $type, array $spec): void {
    expect(zzColumnSpec($type))->toBe($spec);
})->with([
    'a varchar with its length' => ['varchar(120)', ['type' => 'string', 'max' => 120]],
    'a char without its width' => ['char(2)', ['type' => 'string']],
    'a tinyint of one digit' => ['tinyint(1)', ['type' => 'boolean']],
    'a decimal' => ['decimal(8,2)', ['type' => 'number']],
    'an unsigned decimal' => ['decimal(8,2) unsigned', ['type' => 'number']],
    'an unsigned double' => ['double unsigned', ['type' => 'number']],
    'an unsigned float' => ['float(8,2) unsigned', ['type' => 'number']],
    'a double precision' => ['double precision', ['type' => 'number']],
    'an unsigned int' => ['int unsigned', ['type' => 'integer']],
    'an unsigned bigint' => ['bigint(20) unsigned', ['type' => 'integer']],
]);

it('reads the values of an enum column as they are written, commas and quotes included', function (): void {
    expect(zzColumnSpec("enum('Open','a,b','it''s','x\\'y')"))->toBe(['type' => 'enum', 'values' => ['Open', 'a,b', "it's", "x'y"]]);
});

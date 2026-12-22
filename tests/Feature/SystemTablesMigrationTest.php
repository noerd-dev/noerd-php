<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lets the database hold each of them only once', function (string $table, array $columns, string $type = 'unique'): void {
    expect(Schema::hasIndex($table, $columns, $type))->toBeTrue();
})->with([
    'an app' => ['noerd_apps', ['name']],
    'an app of a tenant' => ['noerd_tenant_app', ['tenant_id', 'app_id']],
    'a membership' => ['noerd_tenant_user', ['user_id', 'tenant_id'], 'primary'],
    'an API token' => ['noerd_tenant_user', ['api_token']],
    'an e-mail address' => ['noerd_users', ['email']],
    'a username' => ['noerd_users', ['username']],
    'the settings of a person' => ['noerd_user_settings', ['user_id']],
    'the settings of a tenant' => ['noerd_settings', ['tenant_id']],
    'a language of a tenant' => ['noerd_languages', ['tenant_id', 'code']],
    'a collection of a tenant' => ['noerd_collections', ['tenant_id', 'collection_key']],
]);

it('finds the rows of a tenant through an index', function (string $table, string $column): void {
    expect(collect(Schema::getIndexes($table))->contains(fn(array $index): bool => $index['columns'][0] === $column))->toBeTrue();
})->with([
    'its members' => ['noerd_tenant_user', 'tenant_id'],
    'its apps' => ['noerd_tenant_app', 'tenant_id'],
    'its collection entries' => ['noerd_collection_entries', 'tenant_id'],
    'the entries of a collection' => ['noerd_collection_entries', 'collection_id'],
]);

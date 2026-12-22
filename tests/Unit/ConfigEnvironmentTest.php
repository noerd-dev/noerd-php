<?php

declare(strict_types=1);

use Noerd\Helpers\EnvExample;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('reads only what may differ from server to server from the environment', function (): void {
    $variables = array_keys(EnvExample::variables(dirname(__DIR__, 2) . '/config/noerd.php', 'NOERD_'));

    expect($variables)->toEqualCanonicalizing(['NOERD_TENANTS', 'NOERD_PASSWORD_LOGIN', 'NOERD_REST_ENABLED', 'NOERD_TEMPORARY_DISK', 'NOERD_THEME']);
});

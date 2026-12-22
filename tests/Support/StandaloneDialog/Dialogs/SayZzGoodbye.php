<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StandaloneDialog\Dialogs;

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Dialog;

/**
 * Stands alone and needs the named action zz_goodbye.
 */
final class SayZzGoodbye extends Dialog
{
    protected ?string $yaml = 'zzscreen::say-zz-goodbye-dialog';

    protected ?string $requires = 'zz_goodbye';

    protected bool|string $confirm = true;

    public function description(): string
    {
        return 'Says goodbye.';
    }

    public function defaults(?Model $record): array
    {
        return ['name' => $this->argument('name')];
    }

    public function handle(string $name): void
    {
        $this->answer("Goodbye {$name}.");
    }
}

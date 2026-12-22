<?php

declare(strict_types=1);

namespace Noerd\Tests\Support\StandaloneDialog\Dialogs;

use Illuminate\Database\Eloquent\Model;
use Noerd\Resources\Dialog;
use Noerd\Tests\Support\ScreenOnly\Dialogs\ImportZzItems;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use RuntimeException;

/**
 * Stands alone: it writes an item through its resource and leads on by `next` (goodbye, import, fail).
 */
final class WelcomeZzGuest extends Dialog
{
    public static ?string $unavailable = null;

    protected ?string $yaml = 'zzscreen::welcome-zz-guest-dialog';

    public function description(): string
    {
        return 'Welcomes a guest and writes an item with their name.';
    }

    public function defaults(?Model $record): array
    {
        return ['name' => $this->argument('name')];
    }

    public function unavailable(?Model $record): ?string
    {
        return self::$unavailable;
    }

    public function handle(string $name, ?string $next = null): void
    {
        $item = ZzScreenItemResource::create(['title' => $name]);
        $this->answer("Welcome {$name}.", data: ['item_id' => $item->id]);

        match ($next) {
            'goodbye' => $this->then(SayZzGoodbye::class, arguments: ['name' => $name]),
            'import' => $this->then(ImportZzItems::class, arguments: ['title' => $name]),
            'fail' => throw new RuntimeException('After the item.'),
            default => null,
        };
    }
}

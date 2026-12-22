<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Noerd\Layout\ListCellFormatter;
use Noerd\Models\NoerdLanguage;
use Noerd\Models\NoerdTenant;
use Noerd\Tests\Support\CreatesReaders;
use Noerd\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, CreatesReaders::class);

enum ZzCellBackedStatus: string
{
    case Draft = 'draft';
}

enum ZzCellPureStatus
{
    case Draft;
}

final class ZzCellStringable
{
    public function __toString(): string
    {
        return 'stringable';
    }
}

describe('raw values', function (): void {
    it('unwraps an enum and leaves every other value alone', function (mixed $value, mixed $expected): void {
        expect(ListCellFormatter::scalar($value))->toBe($expected);
    })->with([
        'a backed enum' => [ZzCellBackedStatus::Draft, 'draft'],
        'a pure enum' => [ZzCellPureStatus::Draft, 'Draft'],
        'null' => [null, null],
        'zero' => [0, 0],
        'an array' => [['a' => 'b'], ['a' => 'b']],
    ]);

    it('reads a column value as a boolean', function (mixed $value, bool $expected): void {
        expect(ListCellFormatter::truthy($value))->toBe($expected);
    })->with([
        'true' => [true, true],
        'false' => [false, false],
        '1' => [1, true],
        '0' => [0, false],
        'text 1' => ['1', true],
        'text 0' => ['0', false],
        'null' => [null, false],
        'any other text' => ['anything else', false],
    ]);

    it('writes any value as plain text', function (mixed $value, string $expected): void {
        expect(ListCellFormatter::text($value))->toBe($expected);
    })->with([
        'a list' => [['a', '', 'b', null], 'a, b'],
        'a map' => [['de' => 'Haus', 'en' => 'House'], 'Haus, House'],
        'a stringable object' => [new ZzCellStringable(), 'stringable'],
        'any other object' => [new stdClass(), ''],
        'an enum' => [ZzCellBackedStatus::Draft, 'draft'],
        'true' => [true, '1'],
        'false' => [false, ''],
        'a number' => [42, '42'],
    ]);
});

describe('badge', function (): void {
    it('shows the label of the option, else the value', function (mixed $value, string $expected): void {
        $options = [['value' => 'draft', 'label' => 'Draft'], ['value' => 0, 'label' => 'Zero'], ['value' => 'bare']];

        expect(ListCellFormatter::badgeLabel($value, $options))->toBe($expected);
    })->with([
        'a text' => ['draft', 'Draft'],
        'an enum' => [ZzCellBackedStatus::Draft, 'Draft'],
        'a number' => [0, 'Zero'],
        'a number as text' => ['0', 'Zero'],
        'an option without a label' => ['bare', 'bare'],
        'a value without an option' => ['archived', 'archived'],
        'null' => [null, ''],
    ]);

    it('takes its options as a map of values to labels too', function (): void {
        expect(ListCellFormatter::badgeLabel('open', ['open' => 'Open label', 'closed' => 'Closed']))->toBe('Open label')
            ->and(ListCellFormatter::badgeLabel(1, [1 => 'One']))->toBe('One')
            ->and(ListCellFormatter::badgeLabel('other', ['open' => 'Open label']))->toBe('other');
    });

    it('has the color of its option, null without a known one', function (): void {
        $options = [
            ['value' => 'draft', 'label' => 'Draft', 'color' => 'yellow'],
            ['value' => 0, 'label' => 'Zero', 'color' => 'zz-pink'],
            ['value' => 'done', 'label' => 'Done'],
        ];

        expect(ListCellFormatter::badgeColor(ZzCellBackedStatus::Draft, $options))->toBe('yellow')
            ->and(ListCellFormatter::badgeColor(0, $options))->toBeNull()
            ->and(ListCellFormatter::badgeColor('done', $options))->toBeNull()
            ->and(ListCellFormatter::badgeColor('draft', ['draft' => 'Draft']))->toBeNull();
    });

    it('is translated in a cell', function (): void {
        app()->setLocale('de');

        expect(ListCellFormatter::format('yes', ['type' => 'badge', 'options' => [['value' => 'yes', 'label' => 'Yes']]]))->toBe('Ja');
    });
});

describe('cell', function (): void {
    it('writes numbers and dates in the locale of the reader', function (): void {
        $this->actingAsReader('de-DE', ['currency' => 'EUR', 'locale' => 'en-US']);

        expect(zzNormalizeSpaces(ListCellFormatter::format(1234.5, ['type' => 'currency'])))->toBe('1.234,50 €')
            ->and(ListCellFormatter::format(1234.5, ['type' => 'number']))->toBe('1.234,5')
            ->and(ListCellFormatter::format(0.126, ['type' => 'number']))->toBe('0,13')
            ->and(ListCellFormatter::format('2026-09-03', ['type' => 'date']))->toBe('03.09.2026')
            ->and(ListCellFormatter::format('2026-09-03 14:05:00', ['type' => 'datetime']))->toBe('03.09.2026 14:05')
            ->and(ListCellFormatter::format('2026-09-03 14:05:00', ['type' => 'time']))->toBe('14:05');
    });

    it('shows a text in a number column as it is', function (string $type): void {
        expect(ListCellFormatter::format('n/a', ['type' => $type]))->toBe('n/a');
    })->with(['currency', 'number']);

    it('is empty without a value', function (string $type): void {
        expect(ListCellFormatter::format(null, ['type' => $type, 'field' => 'zz_id']))->toBe('');
    })->with(['text', 'currency', 'number', 'date', 'datetime', 'time', 'boolCheck', 'badge', 'badgeWithText', 'coloredText', 'customAttribute', 'relationBadge', 'richText', 'preview']);

    it('writes a boolean as Yes and No, a check as Yes alone', function (): void {
        expect(ListCellFormatter::format(1, ['type' => 'bool']))->toBe('Yes')
            ->and(ListCellFormatter::format(0, ['type' => 'bool']))->toBe('No')
            ->and(ListCellFormatter::format(null, ['type' => 'bool']))->toBe('No')
            ->and(ListCellFormatter::format(1, ['type' => 'boolCheck']))->toBe('Yes')
            ->and(ListCellFormatter::format(0, ['type' => 'boolCheck']))->toBe('');
    });

    it('is plain text without a type and for an unknown one', function (array $column): void {
        expect(ListCellFormatter::format(['a', 'b'], $column))->toBe('a, b');
    })->with([
        'no type' => [[]],
        'an unknown type' => [['type' => 'zz-unknown']],
    ]);

    it('writes a colored text with its prefix', function (mixed $value, string $expected): void {
        expect(ListCellFormatter::format($value, ['type' => 'coloredText']))->toBe($expected);
    })->with([
        'prefix and text' => [['prefix' => '↳ ', 'text' => 'Child page'], '↳ Child page'],
        'text alone' => [['text' => 'Alone'], 'Alone'],
        'a plain value' => ['Plain', 'Plain'],
    ]);

    it('gives a colored text every key the frontend reads', function (): void {
        $value = ['text' => 'Child page', 'color' => 'green', 'prefix' => '↳ ', 'icon' => 'star'];

        expect(ListCellFormatter::coloredText($value))->toBe($value)
            ->and(ListCellFormatter::coloredText('Plain'))->toBe(['text' => 'Plain', 'color' => null, 'prefix' => '', 'icon' => null]);
    });

    it('sends the name of a color, never another text', function (): void {
        $badge = [['value' => 'open', 'label' => 'Open', 'color' => 'blue'], ['value' => 'done', 'label' => 'Done', 'color' => 'bg-red-500']];

        expect(ListCellFormatter::coloredText(['text' => 'Zz', 'color' => 'bg-red-500'])['color'])->toBeNull()
            ->and(ListCellFormatter::preview(['icon' => 'file', 'color' => 'red'])['color'])->toBe('red')
            ->and(ListCellFormatter::preview(['icon' => 'file', 'color' => 'bg-red-500'])['color'])->toBe('gray')
            ->and(ListCellFormatter::preview(['icon' => 'file'])['color'])->toBe('gray')
            ->and(ListCellFormatter::badgeColor('open', $badge))->toBe('blue')
            ->and(ListCellFormatter::badgeColor('done', $badge))->toBeNull();
    });

    it('writes a badge with its text', function (mixed $value, string $line, array $shape): void {
        expect(ListCellFormatter::format($value, ['type' => 'badgeWithText']))->toBe($line)
            ->and(ListCellFormatter::badgeWithText($value))->toBe($shape);
    })->with([
        'badge and text' => [['badge' => 'Open', 'text' => 'Alice', 'variant' => 'danger'], 'Open Alice', ['badge' => 'Open', 'variant' => 'danger', 'text' => 'Alice']],
        'badge alone' => [['badge' => 'Open'], 'Open', ['badge' => 'Open', 'variant' => 'primary', 'text' => '']],
        'a plain value' => ['Unassigned', 'Unassigned', ['badge' => '', 'variant' => 'primary', 'text' => 'Unassigned']],
    ]);

    it('names a related record the reader may see', function (): void {
        $reader = $this->actingAsReader();
        $tenant = NoerdTenant::factory()->create(['name' => 'Zz Related Tenant']);
        $reader->tenants()->attach($tenant->id);

        expect(ListCellFormatter::format($tenant->id, ['type' => 'relationBadge', 'field' => 'tenant_id']))->toBe('Zz Related Tenant')
            ->and(ListCellFormatter::format($tenant->id, ['type' => 'relationBadge']))->toBe('');
    });

    it('shows a translation in the editing language, else the first one filled in', function (array $column): void {
        session([NoerdLanguage::SESSION_KEY => 'en']);

        expect(ListCellFormatter::format(['de' => 'Haus', 'en' => 'House'], $column))->toBe('House')
            ->and(ListCellFormatter::format(['de' => 'Haus', 'en' => ''], $column))->toBe('Haus');
    })->with([
        'a translatable column' => [['translatable' => true]],
        'a translatable rich text' => [['translatable' => true, 'type' => 'richText']],
    ]);

    it('shows a custom attribute in the editing language', function (): void {
        session([NoerdLanguage::SESSION_KEY => 'de']);

        expect(ListCellFormatter::format(['en' => 'House', 'de' => 'Haus'], ['type' => 'customAttribute']))->toBe('Haus')
            ->and(ListCellFormatter::format('plain', ['type' => 'customAttribute']))->toBe('plain');
    });

    it('shows the start of a rich text without its markup', function (): void {
        expect(ListCellFormatter::format('<p>Salt &amp; <b>pepper</b></p>', ['type' => 'richText']))->toBe('Salt & pepper')
            ->and(ListCellFormatter::format('<p>' . str_repeat('a', 200) . '</p>', ['type' => 'richText']))->toBe(str_repeat('a', 119) . '…');
    });

    it('reads a preview as an address, an icon or both', function (mixed $value, ?string $url, ?string $icon): void {
        expect(ListCellFormatter::preview($value))->toMatchArray(['url' => $url, 'icon' => $icon])
            ->and(ListCellFormatter::format($value, ['type' => 'preview']))->toBe((string) $url);
    })->with([
        'an address' => ['/a.png', '/a.png', null],
        'a map' => [['url' => '/a.png', 'icon' => 'file'], '/a.png', 'file'],
        'an icon' => [['url' => '', 'icon' => 'file'], null, 'file'],
    ]);

    it('has no preview without an address and an icon', function (mixed $value): void {
        expect(ListCellFormatter::preview($value))->toBeNull();
    })->with([
        'a number' => 5,
        'a map without both' => [['label' => 'Zz']],
    ]);
});

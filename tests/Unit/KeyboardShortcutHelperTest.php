<?php

declare(strict_types=1);

use Noerd\Helpers\KeyboardShortcutHelper;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('takes the shortcut of the config, else the default', function (): void {
    config()->set('noerd.keyboard_shortcuts', ['search_focus' => '/']);

    expect(KeyboardShortcutHelper::parse('search_focus', 's'))->toBe(['shortcut' => '/', 'badge' => '/'])
        ->and(KeyboardShortcutHelper::parse('zz_unknown', 's'))->toBe(['shortcut' => 's', 'badge' => 's']);
});

it('writes the badge the way the keyboard of the reader is labeled', function (string $shortcut, string $windows, string $mac): void {
    request()->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0)');
    expect(KeyboardShortcutHelper::parse('zz_unknown', $shortcut)['badge'])->toBe($windows);

    request()->headers->set('User-Agent', 'Mozilla/5.0 (Macintosh)');
    expect(KeyboardShortcutHelper::parse('zz_unknown', $shortcut)['badge'])->toBe($mac);
})->with([
    'control' => ['ctrl+S', 'Ctrl+s', '⌘+s'],
    'the meta key' => ['meta+k', 'Win+k', '⌘+k'],
    'several keys' => ['alt+shift+enter', 'Alt+⇧+↵', '⌥+⇧+↵'],
    'a named key' => ['ctrl+backspace', 'Ctrl+⌫', '⌘+⌫'],
]);

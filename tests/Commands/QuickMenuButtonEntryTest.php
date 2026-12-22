<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\Support\ZzAppConfigsWriter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->quickMenu = appConfigsPath('quick-menu.yml');
    $this->original = File::exists($this->quickMenu) ? File::get($this->quickMenu) : null;
});

afterEach(function (): void {
    $this->original === null ? File::delete($this->quickMenu) : File::put($this->quickMenu, $this->original);
});

it('adds or completes the button once and keeps the text of the project', function (string $before, string $after): void {
    File::put($this->quickMenu, $before);

    $writer = new ZzAppConfigsWriter();
    $writer->ensureQuickMenuButton(['key' => 'zz.pending', 'apps' => ['ZZ']]);
    $writer->ensureQuickMenuButton(['key' => 'zz.pending', 'apps' => ['ZZ']]);

    expect(File::get($this->quickMenu))->toBe($after);
})->with([
    'a new one' => [
        "# The header\nbuttons:\n  # The other one\n  - key: zz.other # kept\n    apps:\n      - OTHER\n",
        "# The header\nbuttons:\n  - key: zz.pending\n    apps:\n      - ZZ\n  # The other one\n  - key: zz.other # kept\n    apps:\n      - OTHER\n",
    ],
    'a further app of an existing one' => [
        "buttons:\n  - key: zz.other # kept\n  - key: zz.pending\n    #policy: zz\n    apps:\n      - OTHER\n\n  # The last one\n  - key: zz.last\n",
        "buttons:\n  - key: zz.other # kept\n  - key: zz.pending\n    apps:\n      - OTHER\n      - ZZ\n    #policy: zz\n\n  # The last one\n  - key: zz.last\n",
    ],
    'the same button in another order' => [
        "buttons:\n  - apps: [ZZ] # ours\n    key: zz.pending\n",
        "buttons:\n  - apps: [ZZ] # ours\n    key: zz.pending\n",
    ],
    'a commented-out one' => [
        "buttons:\n  # - key: zz.pending\n  #   apps:\n  #     - ZZ\n  - key: zz.other\n",
        "buttons:\n  # - key: zz.pending\n  #   apps:\n  #     - ZZ\n  - key: zz.other\n",
    ],
    'an empty file' => ['', "buttons:\n  - key: zz.pending\n    apps:\n      - ZZ\n"],
]);

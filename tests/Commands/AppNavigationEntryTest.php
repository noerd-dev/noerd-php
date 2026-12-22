<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\Support\ZzAppConfigsWriter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->navigation = appConfigsPath('zz-staff/navigation.yml');
    File::ensureDirectoryExists(dirname($this->navigation));

    $this->writer = new ZzAppConfigsWriter();
    $this->addEntry = fn() => $this->writer->ensureAppNavigation('zz-staff', 'People', ['title' => 'Zz Welcome', 'route' => 'zz.welcome', 'icon' => 'user-plus']);
});

afterEach(function (): void {
    File::deleteDirectory(dirname($this->navigation));
});

it('adds the entry once and keeps the text of the project', function (string $before, string $after): void {
    File::put($this->navigation, $before);

    ($this->addEntry)();
    ($this->addEntry)();

    expect(File::get($this->navigation))->toBe($after);
})->with([
    'behind the last entry and what is commented out below it' => [
        "# The menu of the staff\nblocks:\n  - title: Start\n    entries:\n      - title: Home # first\n        route: zz.home\n\n  # People first\n  - title: People\n    entries:\n      - title: \"Staff\"\n        route: zz.staff\n        #icon: users\n\n  - title: Other\n    entries:\n      - title: Rest\n        route: zz.rest\n",
        "# The menu of the staff\nblocks:\n  - title: Start\n    entries:\n      - title: Home # first\n        route: zz.home\n\n  # People first\n  - title: People\n    entries:\n      - title: \"Staff\"\n        route: zz.staff\n        #icon: users\n      - title: Zz Welcome\n        route: zz.welcome\n        icon: user-plus\n\n  - title: Other\n    entries:\n      - title: Rest\n        route: zz.rest\n",
    ],
    'below a dash of its own' => [
        "blocks:\n  -\n    title: People\n    entries:\n      -\n        title: Staff\n        route: zz.staff\n",
        "blocks:\n  -\n    title: People\n    entries:\n      -\n        title: Staff\n        route: zz.staff\n      -\n        title: Zz Welcome\n        route: zz.welcome\n        icon: user-plus\n",
    ],
    'without indentation' => [
        "blocks:\n- title: People\n  entries:\n  - title: Staff\n    route: zz.staff\n",
        "blocks:\n- title: People\n  entries:\n  - title: Staff\n    route: zz.staff\n  - title: Zz Welcome\n    route: zz.welcome\n    icon: user-plus\n",
    ],
    'into an empty block' => [
        "blocks:\n  - title: People\n    entries: [] # none yet\n",
        "blocks:\n  - title: People\n    entries: # none yet\n      - title: Zz Welcome\n        route: zz.welcome\n        icon: user-plus\n",
    ],
    'into a block without entries' => [
        "blocks:\n  - title: People\n    icon: users\n\n  - title: Other\n",
        "blocks:\n  - title: People\n    icon: users\n    entries:\n      - title: Zz Welcome\n        route: zz.welcome\n        icon: user-plus\n\n  - title: Other\n",
    ],
    'in a block that is missing' => [
        "blocks:\n  - title: Other # kept\n    entries:\n      - title: Rest\n        route: zz.rest\ntitle: Menu\n",
        "blocks:\n  - title: Other # kept\n    entries:\n      - title: Rest\n        route: zz.rest\n  - title: People\n    entries:\n      - title: Zz Welcome\n        route: zz.welcome\n        icon: user-plus\ntitle: Menu\n",
    ],
]);

it('leaves an entry of the project as it is', function (string $navigation): void {
    File::put($this->navigation, $navigation);

    ($this->addEntry)();

    expect(File::get($this->navigation))->toBe($navigation);
})->with([
    'changed and in another block' => ["blocks:\n  - title: People\n    entries:\n      - title: Staff\n        route: zz.staff\n  - title: Mine\n    entries:\n      - title: Hello\n        route: zz.welcome\n        icon: hand\n"],
    'commented out' => ["blocks:\n  -\n    title: People\n    entries:\n      #-\n      #  title: 'Zz Welcome'\n      #  route: zz.welcome\n      -\n        title: Staff\n        route: zz.staff\n"],
]);

it('warns about a navigation it cannot edit safely and leaves it alone', function (): void {
    $navigation = "blocks: [{title: People, entries: [{title: Staff, route: zz.staff}]}]\n";
    File::put($this->navigation, $navigation);

    ($this->addEntry)();

    expect(File::get($this->navigation))->toBe($navigation)
        ->and($this->writer->printed())->toContain('add the entry by hand');
});

it('warns when the project has no navigation of the app', function (): void {
    ($this->addEntry)();

    expect(File::exists($this->navigation))->toBeFalse()
        ->and($this->writer->printed())->toContain('app-configs/zz-staff/navigation.yml not found');
});

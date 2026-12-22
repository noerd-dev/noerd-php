<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Noerd\CustomPages\Attributes\Tool;
use Noerd\CustomPages\CustomPage;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Services\TemporaryDownloadService;
use Noerd\Tests\Support\CustomSheet\CustomPages\ZzItemSheet;
use Noerd\Tests\Support\ScreenOnly\Resources\ZzScreenItemResource;
use Noerd\Tests\Support\ScreenOnly\ZzScreenItem;
use Noerd\Tests\Support\UsesScreenItems;
use Noerd\Tests\TestCase;
use Noerd\Uploads\TemporaryUpload;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class, RefreshDatabase::class, UsesScreenItems::class);

/**
 * @param  list<string>  $channels
 */
function zzSheetYaml(array $channels = ['screen', 'mcp']): void
{
    $path = appConfigsPath('zzscreen/custom/zz-item-sheet.yml');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, Yaml::dump(['apps' => ['ZZSCREEN'], 'channels' => $channels]));
    StaticConfigHelper::flushRuntimeCaches();
}

function zzSheetTool(string $tool, array $input = []): string
{
    return route('zz.item-sheet.tool', ['modelId' => test()->item->id, 'tool' => $tool, ...$input], absolute: false);
}

beforeEach(function (): void {
    actingAsNoerdUserForApp('ZZSCREEN');
    $this->writeItemScreens();
    zzSheetYaml();

    app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\CustomSheet\\Resources');
    Route::middleware('noerd')->group(fn() => Route::noerd('zz-items/{modelId}/sheet', ZzItemSheet::class)->name('zz.item-sheet'));
    $this->routeItems();

    $this->item = ZzScreenItem::create(['title' => 'Draft']);
    $this->sheet = "/zz-items/{$this->item->id}/sheet";
});

afterEach(function (): void {
    File::deleteDirectory(TemporaryUpload::directory());
    File::deleteDirectory(app(TemporaryDownloadService::class)->directory());
});

describe('the page', function (): void {
    it('gets its props and the addresses of its tools, by their method', function (): void {
        $this->get($this->sheet)
            ->assertOk()
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->component('zzscreen/ZzItemSheet')
                ->where('heading', 'DRAFT')
                ->where('custom.tools.rename', [
                    'url' => zzSheetTool('rename'),
                    'readOnly' => false,
                    'confirm' => 'Rename the item?',
                    'destructive' => false,
                ])
                ->where('custom.tools.shout.readOnly', true)
                ->has('custom.tools.print')
                ->missing('custom.tools.helper'));
    });

    it('names where its resources are listed and written, only what the person may do', function (): void {
        $addresses = fn(): array => $this->get($this->sheet)->assertOk()->inertiaProps('custom.resources.zz_screen_item');

        expect($addresses())->toMatchArray(['list' => '/zz-items', 'create' => '/zz-items', 'update' => '/zz-items/:id', 'delete' => null]);

        allowOnlyReading();

        expect($addresses())->toMatchArray(['list' => '/zz-items', 'create' => null, 'update' => null, 'delete' => null]);
    });

    it('names the steps of its resources, for one record with a place for its id, only what the person may run', function (): void {
        $this->writeItemScreens(
            ['actions' => [['label' => 'Import', 'dialog' => 'import_zz_items'], ['label' => 'Reset', 'action' => 'reset_zz_items']]],
            ['actions' => [['label' => 'Archive', 'dialog' => 'archive_zz_item'], ['label' => 'Lost', 'action' => 'mark_zz_item_lost']]],
        );
        $steps = fn(): array => $this->get($this->sheet)->assertOk()->inertiaProps('custom.resources.zz_screen_item.actions');

        expect($steps())->toEqual([
            'archive_zz_item' => ['url' => '/zz-items/:id/dialogs/archive_zz_item', 'confirm' => null, 'destructive' => false, 'dialog' => true],
            'import_zz_items' => ['url' => '/zz-items/dialogs/import_zz_items', 'confirm' => null, 'destructive' => false, 'dialog' => true],
            'mark_zz_item_lost' => ['url' => '/zz-items/:id/actions/mark_zz_item_lost', 'confirm' => null, 'destructive' => true, 'dialog' => false],
            'reset_zz_items' => ['url' => '/zz-items/bulk/reset_zz_items', 'confirm' => 'Clear the status of every item?', 'destructive' => true, 'dialog' => false],
        ]);

        Gate::define(AccessHelper::ACTION_GATE, fn(mixed $user, string $key): bool => $key !== 'zz_archive');

        expect($steps())->toHaveCount(3)->not->toHaveKey('archive_zz_item');

        allowOnlyReading();

        expect($steps())->toBe([]);
    });

    it('is not found for a record of another tenant', function (): void {
        $foreign = inTenant(NoerdTenant::factory()->create(), fn() => ZzScreenItem::create(['title' => 'Foreign']));

        $this->get("/zz-items/{$foreign->id}/sheet")->assertNotFound();
        $this->getJson(route('zz.item-sheet.tool', ['modelId' => $foreign->id, 'tool' => 'shout']))->assertNotFound();
    });

    it('is not found while its YAML does not name the screen', function (): void {
        zzSheetYaml(['mcp']);

        $this->get($this->sheet)->assertNotFound();
    });
});

describe('a tool', function (): void {
    it('runs with the record of the page and its validated input', function (): void {
        $this->getJson(zzSheetTool('shout', ['times' => 2]))->assertOk()->assertJsonPath('data', 'DRAFT DRAFT');

        $this->postJson(zzSheetTool('rename'), ['title' => 'Final'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Final')
            ->assertJsonPath('flash.message', 'Item renamed.');

        expect($this->item->fresh()->title)->toBe('Final');
    });

    it('leads on to the page it answers', function (): void {
        $answer = $this->postJson(zzSheetTool('copy'), [], TestCase::FRAME_WRITE)
            ->assertOk()
            ->assertJsonPath('flash.message', 'Item copied.')
            ->assertJsonPath('close', false);
        $copy = $answer->json('data');

        $answer->assertJsonPath('redirect', "/zz-items/{$copy}/sheet");
        $this->post(zzSheetTool('copy'))->assertRedirect('/zz-items/' . ($copy + 1) . '/sheet');
    });

    it('refuses an input its rules do not accept', function (array $input): void {
        $this->postJson(zzSheetTool('rename'), $input)->assertUnprocessable()->assertJsonValidationErrors('title');

        expect($this->item->fresh()->title)->toBe('Draft');
    })->with([
        'too long' => [['title' => str_repeat('x', 21)]],
        'missing' => [[]],
    ]);

    it('runs on GET only while it writes nothing', function (): void {
        $this->getJson(zzSheetTool('rename', ['title' => 'Final']))->assertMethodNotAllowed();

        expect($this->item->fresh()->title)->toBe('Draft');
    });

    it('is no public method without #[Tool]', function (): void {
        $this->postJson(zzSheetTool('helper'))->assertNotFound();
    });

    it('that writes is left out and refused without the write permission', function (): void {
        allowOnlyReading();

        $this->get($this->sheet)
            ->assertInertia(fn(AssertableInertia $page) => $page
                ->missing('custom.tools.rename')
                ->has('custom.tools.shout'));
        $this->postJson(zzSheetTool('rename'), ['title' => 'Final'])->assertForbidden();
    });

    it('sends a file as a download', function (): void {
        $this->get(zzSheetTool('export'))->assertOk()->assertDownload('Draft.csv');
    });

    it('takes a file as a reference, as base64 or from a form and links the one it answers', function (Closure $file): void {
        $link = $this->post(zzSheetTool('import'), ['file' => $file()], ['Accept' => 'application/json'])->assertOk()->json('flash.downloads.0');

        expect($this->item->refresh()->title)->toBe('From the file');

        // The link needs no session.
        Auth::guard('noerd')->logout();

        expect($this->get($link)->assertOk()->streamedContent())->toBe('Read a.txt');
    })->with([
        'a reference' => [fn(): string => TemporaryUpload::keep(UploadedFile::fake()->createWithContent('a.txt', 'From the file'))->reference()],
        'base64' => [fn(): array => ['name' => 'a.txt', 'content_base64' => base64_encode('From the file')]],
        'a form' => [fn(): UploadedFile => UploadedFile::fake()->createWithContent('a.txt', 'From the file')],
    ]);

    it('takes the file of a reference once', function (): void {
        $reference = TemporaryUpload::keep(UploadedFile::fake()->createWithContent('a.txt', 'Once'))->reference();

        $this->postJson(zzSheetTool('import'), ['file' => $reference])->assertOk();

        expect(TemporaryUpload::fromReference($reference))->toBeNull();
    });

    it('refuses what is no file of its kind', function (mixed $file): void {
        $this->postJson(zzSheetTool('import'), ['file' => $file])->assertUnprocessable()->assertJsonValidationErrors('file');

        expect($this->item->fresh()->title)->toBe('Draft');
    })->with([
        'another kind' => [['name' => 'a.pdf', 'content_base64' => 'YQ==']],
        'a script' => [['name' => 'a.php', 'content_base64' => 'YQ==']],
        'broken base64' => [['name' => 'a.txt', 'content_base64' => '%%%']],
        'an unknown reference' => ['noerd-upload:gone'],
        'a text' => ['text'],
    ]);
});

it('refuses a #[Tool] no channel could call', function (CustomPage $custom, string $reason): void {
    expect(fn() => $custom->tools())->toThrow(LogicException::class, $reason);
})->with([
    'a private method' => [fn(): CustomPage => new class extends CustomPage {
        #[Tool('Hidden.')]
        private function hidden(): void {}
    }, 'must be a public method of the instance'],
    'an input named like the id of its record' => [fn(): CustomPage => new class extends CustomPage {
        protected ?string $resource = ZzScreenItemResource::class;

        #[Tool('Notes.')]
        public function note(string $id): void {}
    }, 'which is the record of the page on every channel'],
    'inputs without names' => [fn(): CustomPage => new class extends CustomPage {
        #[Tool('Notes.')]
        public function note(array $data): void {}
    }, 'names its inputs one by one'],
]);

<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Noerd\Contracts\MediaResolverContract;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\UploadLimits;
use Noerd\Models\NoerdTenant;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\DialogFields;
use Noerd\Services\FieldTypeRegistryService;
use Noerd\Services\NullMediaResolverService;
use Noerd\Tests\TestCase;
use Noerd\Uploads\FieldUploads;
use Noerd\Uploads\TemporaryUpload;
use Noerd\Uploads\UploadField;

uses(TestCase::class, RefreshDatabase::class);

function zzUploaded(string $kind = 'file', ?UploadedFile $file = null): TemporaryUpload
{
    $response = test()->post(route('noerd.uploads.store'), ['kind' => $kind, 'files' => [$file ?? UploadedFile::fake()->create('contract.pdf', 12, 'application/pdf')]], ['Accept' => 'application/json']);
    $response->assertCreated();

    return TemporaryUpload::fromReference($response->json('uploads.0.reference'));
}

// `UploadedFile::fake()->create()` only claims its size until the file is moved.
function zzFile(string $name, int $kilobytes): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, str_repeat('a', $kilobytes * 1024));
}

function zzKeptFiles(): int
{
    return is_dir(TemporaryUpload::directory()) ? count(File::files(TemporaryUpload::directory())) : 0;
}

/**
 * A media library holding these images and other files.
 *
 * @param  list<int>  $images
 * @param  list<int>  $files
 */
function zzMediaLibrary(array $images = [], array $files = []): MediaResolverContract
{
    return new class ($images, $files) implements MediaResolverContract {
        private NullMediaResolverService $nullMediaResolverService;

        public function __construct(private array $images, private array $files)
        {
            $this->nullMediaResolverService = new NullMediaResolverService();
        }

        public function getPreviewUrl(int $mediaId): ?string
        {
            return null;
        }

        public function exists(int $mediaId): bool
        {
            return in_array($mediaId, [...$this->images, ...$this->files], true);
        }

        public function file(int $mediaId): ?array
        {
            return null;
        }

        public function getRelativeUrl(int $mediaId): ?string
        {
            return null;
        }

        public function getImageUrl(int $mediaId, string $variant = 'web'): ?string
        {
            return null;
        }

        public function storeUploadedFile(mixed $uploadedFile): int|string|null
        {
            return $this->nullMediaResolverService->storeUploadedFile($uploadedFile);
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function isImage(int $mediaId): bool
        {
            return in_array($mediaId, $this->images, true);
        }

        public function pickerUrl(?string $kind = 'image'): ?string
        {
            return '/zz-media/picker?kind=' . $kind;
        }
    };
}

/**
 * A limit in kilobytes as the php.ini of this run caps it.
 */
function zzServerCapped(int $kilobytes): int
{
    $server = intdiv(UploadLimits::maxFileBytes(), 1024);

    return $server > 0 ? min($server, $kilobytes) : $kilobytes;
}

beforeEach(function (): void {
    File::deleteDirectory(TemporaryUpload::directory());
    Storage::fake('public');
    $this->user = NoerdUser::factory()->withExampleTenant()->create();
    $this->actingAs($this->user);
});

afterEach(function (): void {
    File::deleteDirectory(TemporaryUpload::directory());
});

describe('the upload endpoint', function (): void {
    it('keeps the files and answers their references, without a path on the server', function (): void {
        $response = $this->post(route('noerd.uploads.store'), [
            'files' => [
                zzFile('contract.pdf', 12),
                UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonCount(2, 'uploads')
            ->assertJsonPath('uploads.0.name', 'contract.pdf')
            ->assertJsonPath('uploads.0.size', 12 * 1024)
            ->assertJsonPath('uploads.1.name', 'notes.txt')
            ->assertJsonPath('uploads.1.size', 5);

        $reference = $response->json('uploads.1.reference');

        expect($reference)->toStartWith(TemporaryUpload::PREFIX)
            ->and(TemporaryUpload::fromReference($reference)?->getContent())->toBe('hello')
            ->and($response->content())->not->toContain('noerd-tmp');
    });

    it('is throttled and open to signed-in people only', function (): void {
        expect(Route::getRoutes()->getByName('noerd.uploads.store')->gatherMiddleware())->toContain('noerd', 'throttle:60,1,noerd-uploads');

        auth()->guard(NoerdAuth::guardName())->logout();

        $response = $this->post(route('noerd.uploads.store'), ['files' => [UploadedFile::fake()->create('a.pdf', 1)]], ['Accept' => 'application/json']);

        expect($response->status())->toBeIn([302, 401])
            ->and(zzKeptFiles())->toBe(0);
    });

    it('refuses what it could not keep', function (array $payload, string $field): void {
        $this->post(route('noerd.uploads.store'), $payload, ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        expect(zzKeptFiles())->toBe(0);
    })->with([
        'no files' => [[], 'files'],
        'a file a server would run' => [fn(): array => ['files' => [UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;')]], 'files.0'],
        'an unknown kind' => [fn(): array => ['kind' => 'video', 'files' => [UploadedFile::fake()->create('a.pdf', 1)]], 'kind'],
        'a file of another type as an image' => [fn(): array => ['kind' => 'image', 'files' => [UploadedFile::fake()->create('contract.pdf', 4, 'application/pdf')]], 'files.0'],
        'an image that may carry a script' => [fn(): array => ['kind' => 'image', 'files' => [UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]], 'files.0'],
    ]);

    it('refuses a file larger than the server takes', function (): void {
        $file = UploadedFile::fake()->create('big.pdf', UploadField::maxKilobytes([]) + 1, 'application/pdf');

        $this->post(route('noerd.uploads.store'), ['files' => [$file]], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files.0');
    })->skip(fn(): bool => UploadField::maxKilobytes([]) === 0, 'The php.ini of this run sets no limit.');

    it('takes an image for an image field', function (): void {
        $this->post(route('noerd.uploads.store'), ['kind' => 'image', 'files' => [UploadedFile::fake()->image('logo.png', 20, 20)]], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('uploads.0.name', 'logo.png');
    });

    it('keeps no file of a person without a tenant', function (): void {
        $this->actingAs(NoerdUser::factory()->create(), NoerdAuth::GUARD);
        TenantHelper::clear();

        $this->post(route('noerd.uploads.store'), ['files' => [zzFile('a.pdf', 1)]], ['Accept' => 'application/json'])->assertForbidden();

        expect(zzKeptFiles())->toBe(0);
    });

    it('removes an upload of the person and knows nothing of anybody else\'s', function (): void {
        $upload = zzUploaded();

        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
        $this->delete(route('noerd.uploads.destroy', $upload->id()), [], ['Accept' => 'application/json'])->assertNotFound();
        expect($upload->exists())->toBeTrue();

        $this->actingAs($this->user);
        $this->delete(route('noerd.uploads.destroy', '../../.env'), [], ['Accept' => 'application/json'])->assertNotFound();
        $this->delete(route('noerd.uploads.destroy', $upload->id()), [], ['Accept' => 'application/json'])->assertOk();

        expect($upload->exists())->toBeFalse()
            ->and(zzKeptFiles())->toBe(0);
    });
});

describe('a temporary upload', function (): void {
    it('resolves only for the person who sent it, in the tenant they sent it for', function (): void {
        $reference = zzUploaded()->reference();

        expect(TemporaryUpload::fromReference($reference))->not->toBeNull()
            ->and(TemporaryUpload::fromReference('noerd-upload:../../../.env'))->toBeNull()
            ->and(TemporaryUpload::fromReference('/etc/passwd'))->toBeNull();

        $selected = TenantHelper::getSelectedTenantId();
        TenantHelper::setSelectedTenantId(NoerdTenant::factory()->create()->id);
        expect(TemporaryUpload::fromReference($reference))->toBeNull();
        TenantHelper::setSelectedTenantId($selected);
        expect(TemporaryUpload::fromReference($reference))->not->toBeNull();

        $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());
        expect(TemporaryUpload::fromReference($reference))->toBeNull();
    });

    it('is pruned once its lifetime is over', function (): void {
        $upload = zzUploaded();
        $expired = now()->subMinutes(TemporaryUpload::LIFETIME_MINUTES + 1)->getTimestamp();

        expect(TemporaryUpload::prune())->toBe(0);

        touch($upload->getPathname(), $expired);
        touch($upload->getPathname() . '.json', $expired);

        expect(TemporaryUpload::prune())->toBe(2)
            ->and(TemporaryUpload::fromReference($upload->reference()))->toBeNull();
    });
});

describe('saving a form with uploads', function (): void {
    beforeEach(function (): void {
        $this->fields = [
            ['field' => 'name', 'label' => 'Name', 'type' => 'text'],
            ['type' => 'block', 'fields' => [['field' => 'logo', 'type' => 'image', 'maxSize' => 512]]],
            ['field' => 'contract', 'type' => 'file', 'accept' => 'pdf, .DOCX', 'maxSize' => 20],
            ['field' => 'attachments', 'type' => 'dropzone'],
        ];
    });

    it('stores an uploaded image once and writes its lasting reference into the record', function (): void {
        $upload = zzUploaded('image', UploadedFile::fake()->image('logo.png', 20, 20));

        $data = FieldUploads::persist(['name' => 'Acme', 'logo' => $upload->reference()], $this->fields);

        expect($data['name'])->toBe('Acme')
            ->and($data['logo'])->toStartWith('/storage/uploads/')
            ->and(Storage::disk('public')->exists(mb_substr($data['logo'], mb_strlen('/storage/'))))->toBeTrue();

        // A form sent a second time after a refused save names the same upload.
        expect(FieldUploads::persist(['logo' => $upload->reference()], $this->fields)['logo'])->toBe($data['logo'])
            ->and(Storage::disk('public')->allFiles())->toHaveCount(1);
    });

    it('leaves a stored image, an emptied one and a form without the field alone', function (): void {
        $kept = ['logo' => '/storage/uploads/kept.png'];

        expect(FieldUploads::persist($kept, $this->fields, fn(): array => $kept))->toBe($kept)
            ->and(FieldUploads::persist(['logo' => null], $this->fields))->toBe(['logo' => null])
            ->and(FieldUploads::persist(['logo' => 12], $this->fields, fn(): array => ['logo' => 12]))->toBe(['logo' => 12])
            ->and(FieldUploads::persist(['name' => 'Acme'], $this->fields))->toBe(['name' => 'Acme']);
    });

    it('refuses an address or a path nobody uploaded', function (mixed $value): void {
        expect(fn() => FieldUploads::persist(['logo' => $value], $this->fields, fn(): array => ['logo' => '/storage/uploads/kept.png']))
            ->toThrow(fn(ValidationException $exception) => expect($exception->errors())->toHaveKey('logo'));
    })->with([
        'an address' => ['https://example.test/x.png'],
        'a path' => ['/storage/media/99/secret.png'],
        'a script' => ['javascript:alert(1)'],
        'a list' => [['x.png']],
    ]);

    it('refuses a file that hides a page behind the name of another type', function (string $name, string $content, bool $refused): void {
        $upload = zzUploaded('file', UploadedFile::fake()->createWithContent($name, $content));
        $fails = false;
        FieldUploads::rule([])('contract', $upload, function () use (&$fails): void {
            $fails = true;
        });

        expect($fails)->toBe($refused);
    })->with([
        'HTML as PDF' => ['evil.pdf', '<!DOCTYPE html><html><script>alert(1)</script></html>', true],
        'SVG as image' => ['evil.png', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>', true],
        'an honest XML' => ['invoice.xml', '<?xml version="1.0"?><invoice/>', false],
        'a text with markup' => ['readme.md', '<!DOCTYPE html><html></html>', false],
        'a PDF' => ['contract.pdf', "%PDF-1.4\n%%EOF", false],
    ]);

    it('stores a text with markup under the extension it came with', function (): void {
        $upload = zzUploaded('file', UploadedFile::fake()->createWithContent('readme.md', '<!DOCTYPE html><html></html>'));

        expect($upload->store('contracts', 'public'))->toStartWith('contracts/')->toEndWith('.md');
    });

    it('refuses an image upload that is unknown, of somebody else or no image', function (string $reference): void {
        expect(fn() => FieldUploads::persist(['logo' => $reference], $this->fields))
            ->toThrow(fn(ValidationException $exception) => expect($exception->errors())->toHaveKey('logo'));
        expect(Storage::disk('public')->allFiles())->toBe([]);
    })->with([
        'unknown' => ['noerd-upload:' . str_repeat('a', 40)],
        'sent as a plain file' => [fn(): string => zzUploaded()->reference()],
        'of somebody else' => [function (): string {
            $reference = zzUploaded('image', UploadedFile::fake()->image('logo.png', 20, 20))->reference();
            $this->actingAs(NoerdUser::factory()->withExampleTenant()->create());

            return $reference;
        }],
    ]);

    it('takes an image chosen from the media library only when the tenant holds it as an image', function (): void {
        app()->instance(MediaResolverContract::class, zzMediaLibrary(images: [21], files: [22]));

        expect(FieldUploads::persist(['logo' => '21'], $this->fields, fn(): array => ['logo' => 12])['logo'])->toBe(21);

        foreach ([22, 99] as $id) {
            expect(fn() => FieldUploads::persist(['logo' => $id], $this->fields, fn(): array => ['logo' => 12]))
                ->toThrow(fn(ValidationException $exception) => expect($exception->errors())->toHaveKey('logo'));
        }

        expect(fn() => FieldUploads::persist(['logo' => 99], $this->fields))->toThrow(ValidationException::class);
    });

    it('hands the uploads of a file field on as files', function (): void {
        $contract = zzUploaded();
        $first = zzUploaded('file', UploadedFile::fake()->createWithContent('a.txt', 'a'));
        $second = zzUploaded('file', UploadedFile::fake()->createWithContent('b.txt', 'b'));
        $data = ['name' => 'Acme', 'contract' => $contract->reference(), 'attachments' => [$first->reference(), $second->reference()]];

        $resolved = FieldUploads::resolved($data, DialogFields::of($this->fields));

        expect($resolved['name'])->toBe('Acme')
            ->and($resolved['contract'])->toBeInstanceOf(TemporaryUpload::class)
            ->and($resolved['contract']->getClientOriginalName())->toBe('contract.pdf')
            ->and(array_map(fn(TemporaryUpload $upload): string => $upload->getContent(), $resolved['attachments']))->toBe(['a', 'b']);

        FieldUploads::discard($resolved);

        expect(TemporaryUpload::fromReference($contract->reference()))->toBeNull();
    });

    it('takes a file of an accepted type, whatever the case of its name', function (): void {
        $field = DialogFields::of($this->fields)[2];
        $reference = zzUploaded('file', UploadedFile::fake()->create('Offer.DOCX', 5))->reference();

        expect(Validator::make(FieldUploads::resolved(['contract' => $reference], [$field]), $field->validationRules(true))->passes())->toBeTrue();
    });

    it('refuses a file its field does not take', function (string|array $contract): void {
        $field = DialogFields::of($this->fields)[2];

        expect(fn() => Validator::make(FieldUploads::resolved(['contract' => $contract], [$field]), $field->validationRules(true))->validate())
            ->toThrow(fn(ValidationException $exception) => expect($exception->errors())->toHaveKey('contract'));
    })->with([
        'another type' => [fn(): string => zzUploaded('file', UploadedFile::fake()->createWithContent('a.txt', 'a'))->reference()],
        'too large' => [fn(): string => zzUploaded('file', zzFile('big.pdf', 21))->reference()],
        'several files' => [fn(): array => [zzUploaded()->reference(), zzUploaded()->reference()]],
        'an unknown upload' => ['noerd-upload:' . str_repeat('b', 40)],
    ]);
});

describe('what an upload field tells its element', function (): void {
    it('names the endpoint, what the field accepts and its limits, at most those of the server', function (): void {
        $fieldTypeRegistryService = app(FieldTypeRegistryService::class);

        $file = $fieldTypeRegistryService->get('file')->resolveProps(['field' => 'contract', 'type' => 'file', 'accept' => 'pdf,.docx', 'maxSize' => 512, 'multiple' => true]);

        expect($fieldTypeRegistryService->get('file')->target)->toBe('noerd::file')
            ->and($file['upload'])->toMatchArray([
                'url' => route('noerd.uploads.store', [], false),
                'kind' => 'file',
                'multiple' => true,
                'accept' => '.pdf,.docx',
                'extensions' => ['pdf', 'docx'],
                'maxFileSize' => 512 * 1024,
            ])
            ->and($file['upload']['chunk']['files'])->toBeGreaterThan(0)
            ->and($file)->not->toHaveKey('preview');

        $dropzone = $fieldTypeRegistryService->get('dropzone')->resolveProps(['field' => 'attachments', 'type' => 'dropzone', 'maxSize' => 999999]);

        expect($fieldTypeRegistryService->get('dropzone')->target)->toBe('noerd::dropzone')
            ->and($dropzone['upload']['multiple'])->toBeTrue()
            ->and($dropzone['upload']['accept'])->toBeNull()
            ->and($dropzone['upload']['maxFileSize'])->toBe(zzServerCapped(999999) * 1024);
    });

    it('shows a stored image and none for an upload that waits for the save', function (): void {
        $image = app(FieldTypeRegistryService::class)->get('image');
        $field = ['field' => 'logo', 'type' => 'image', 'multiple' => true];

        $stored = $image->resolveProps($field, ['logo' => '/storage/uploads/logo.png'], 5);

        expect($image->target)->toBe('noerd::image')
            ->and($stored['preview'])->toBe('/storage/uploads/logo.png')
            ->and($stored['upload']['kind'])->toBe('image')
            ->and($stored['upload']['multiple'])->toBeFalse()
            ->and($stored['upload']['extensions'])->toBe(FieldUploads::IMAGE_EXTENSIONS)
            ->and($image->resolveProps($field, ['logo' => 'noerd-upload:' . str_repeat('a', 40)])['preview'])->toBeNull()
            ->and($image->resolveProps($field, [])['preview'])->toBeNull();
    });

    it('offers the picker of the media library, and nothing of it while there is none or it fails', function (): void {
        $image = app(FieldTypeRegistryService::class)->get('image');
        $offered = function () use ($image): array {
            $props = $image->resolveProps(['field' => 'logo', 'type' => 'image'], ['logo' => 7]);

            return [$props['upload']['picker'], $props['preview']];
        };

        expect($offered())->toBe([null, null]);

        app()->instance(MediaResolverContract::class, zzMediaLibrary());
        expect($offered())->toBe(['/zz-media/picker?kind=image', null]);

        $this->mock(MediaResolverContract::class)->shouldReceive('pickerUrl', 'getPreviewUrl')->andThrow(new RuntimeException('zz'));
        expect($offered())->toBe([null, null]);
    });
});

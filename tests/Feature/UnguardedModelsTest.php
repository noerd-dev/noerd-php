<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\SchemaColumnCache;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\ModelResource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\TestCase;
use Noerd\Traits\NoerdModel;

uses(TestCase::class, RefreshDatabase::class);

class ZzSealedNote extends Model
{
    use NoerdModel;

    protected $table = 'zz_sealed_notes';

    protected $guarded = ['id', 'approved'];
}

class ZzPlainNote extends Model
{
    use NoerdModel;

    protected $table = 'zz_sealed_notes';
}

class ZzSealedNoteResource extends ModelResource
{
    protected string|false|null $listYaml = 'zzsealed::zz-sealed-notes-list';

    protected string|false|null $detailYaml = 'zzsealed::zz-sealed-note-detail';

    public static function model(): string
    {
        return ZzSealedNote::class;
    }
}

class ZzPlainNoteResource extends ZzSealedNoteResource
{
    public static function model(): string
    {
        return ZzPlainNote::class;
    }
}

beforeEach(function (): void {
    Schema::create('zz_sealed_notes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tenant_id');
        $table->string('title');
        $table->string('approved')->default('no');
        $table->timestamps();
    });
    $this->reopenTransaction();

    writeScreenYaml('zzsealed::zz-sealed-notes-list', ['columns' => [['field' => 'title'], ['field' => 'approved']]]);
    writeScreenYaml('zzsealed::zz-sealed-note-detail', ['fields' => [
        ['field' => 'title', 'type' => 'text'],
        ['field' => 'approved', 'type' => 'text'],
    ]], 'detail');

    $user = actingAsNoerdUserForApp('ZZSEALED');
    $this->context = new ResourceContext((int) $user->selected_tenant_id, ResourceContext::API, user: NoerdAuth::user());
    $this->resourceGateway = app(ResourceGateway::class);

    SchemaColumnCache::clear();
    StaticConfigHelper::flushRuntimeCaches();

    $resourceRegistry = app(ResourceRegistry::class);
    $resourceRegistry->register(ZzSealedNoteResource::class, 'zz_sealed_note', ['plural' => 'zz_sealed_notes', 'label' => 'note', 'channels' => ['api']]);
    $resourceRegistry->register(ZzPlainNoteResource::class, 'zz_plain_note', ['plural' => 'zz_plain_notes', 'label' => 'note', 'channels' => ['api']]);
});

afterEach(function (): void {
    Model::reguard();
    Schema::dropIfExists('zz_sealed_notes');
    File::deleteDirectory(appConfigsPath('zzsealed'));
    SchemaColumnCache::clear();
});

it('never writes an attribute the model guards by name', function (bool $unguarded): void {
    Model::unguard($unguarded);

    $screen = $this->context->nested();
    $note = $this->resourceGateway->create('zz_sealed_note', $screen, ['title' => 'First', 'approved' => 'yes']);
    expect($note->refresh()->approved)->toBe('no');

    $this->resourceGateway->update('zz_sealed_note', $screen, $note->id, ['title' => 'Second', 'approved' => 'yes']);
    expect($note->refresh()->approved)->toBe('no')
        ->and($note->title)->toBe('Second')
        ->and(fn() => $this->resourceGateway->update('zz_sealed_note', $this->context, $note->id, ['approved' => 'yes']))->toThrow(ValidationException::class);
})->with(['guarded models' => false, 'Model::unguard()' => true]);

it('writes a model without $guarded while the application unguards its models', function (): void {
    Model::unguard();

    $note = $this->resourceGateway->create('zz_plain_note', $this->context, ['title' => 'First', 'approved' => 'yes']);

    expect($note->refresh()->approved)->toBe('yes');
});

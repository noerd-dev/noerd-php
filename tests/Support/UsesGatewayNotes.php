<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Models\NoerdTenant;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNote;
use Noerd\Tests\Support\GatewaySteps\ZzGatewayNoteResource;

/**
 * The resource `zz_note` of the app ZZGATE with declared fields, its table and its list; a call brings its form along.
 */
trait UsesGatewayNotes
{
    protected ResourceGateway $gateway;

    protected function setUpUsesGatewayNotes(): void
    {
        Schema::create('zz_gateway_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->string('email')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });
        $this->reopenTransaction();

        app(ResourceDirectory::class)->addNamespace('Noerd\\Tests\\Support\\GatewaySteps\\Resources');
        $this->registerNote();
        $this->writeNoteList(['title', 'email', 'status', 'parent_id']);
        $this->gateway = app(ResourceGateway::class);
    }

    protected function tearDownUsesGatewayNotes(): void
    {
        ZzGatewayNoteResource::$startValues = null;
        Schema::dropIfExists('zz_gateway_notes');
        File::deleteDirectory(appConfigsPath('zzgateway'));
        File::deleteDirectory(appConfigsPath('zzgateapp'));
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * @param  array<string, mixed>  $contract
     * @param  array<string, array<string, mixed>>  $fields
     */
    protected function registerNote(array $contract = [], array $fields = []): void
    {
        app(ResourceRegistry::class)->register(ZzGatewayNoteResource::class, 'zz_note', [
            'plural' => 'zz_notes',
            'label' => 'note',
            'channels' => [ResourceContext::API, ResourceContext::MCP],
            'fields' => [
                'title' => ['type' => 'string', 'required' => true, 'max' => 50],
                'email' => ['type' => 'string', 'nullable' => true, 'format' => 'email'],
                'status' => ['type' => 'enum', 'values' => ['open', 'done'], 'nullable' => true],
                'parent_id' => ['type' => 'reference', 'resource' => 'zz_note', 'nullable' => true],
                'created_at' => ['type' => 'datetime', 'readOnly' => true],
                ...$fields,
            ],
            'filters' => ['status' => ['type' => 'enum', 'values' => ['open', 'done']]],
            'sort' => ['title'],
            ...$contract,
        ]);
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $config
     */
    protected function writeNoteList(array $columns = ['title'], array $config = [], ?string $view = null, string $app = 'zzgateway'): void
    {
        writeScreenYaml("{$app}::zz-gateway-notes-list" . ($view === null ? '' : "--{$view}"), [
            'title' => 'Notes',
            ...(isset($config['access']) ? [] : ['apps' => ['ZZGATE']]),
            'filters' => [['field' => 'status', 'type' => 'picklist']],
            'columns' => array_map(fn(string $field): array => ['field' => $field], $columns),
            ...$config,
        ]);
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    protected function writeNoteDetail(array $fields, string $app = 'zzgateway'): void
    {
        writeScreenYaml("{$app}::zz-gateway-note-detail", ['apps' => ['ZZGATE'], 'fields' => $fields], 'detail');
        StaticConfigHelper::flushRuntimeCaches();
    }

    /**
     * The form of the note, its fields changed by name and followed by further ones.
     *
     * @param  array<string, array<string, mixed>>  $changes
     * @param  list<array<string, mixed>>  $further
     * @return array<string, mixed>
     */
    protected function noteForm(array $changes = [], array $further = []): array
    {
        $fields = [
            ['field' => 'title', 'label' => 'Title', 'type' => 'text'],
            ['field' => 'email', 'label' => 'Email', 'type' => 'email'],
            ['field' => 'status', 'label' => 'Status', 'type' => 'text'],
            ['field' => 'parent_id', 'label' => 'Parent', 'type' => 'number'],
            ['field' => 'created_at', 'label' => 'Created', 'type' => 'datetime', 'readOnly' => true],
        ];

        return [
            'fields' => [...array_map(fn(array $field): array => [...$field, ...($changes[$field['field']] ?? [])], $fields), ...$further],
            'actions' => [['label' => 'Close', 'dialog' => 'close_zz_note']],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $form
     */
    protected function noteContext(?array $form = null, string $channel = ResourceContext::API): ResourceContext
    {
        return new ResourceContext(TenantHelper::requireTenantId(), $channel, layout: $form ?? $this->noteForm(), user: NoerdAuth::user());
    }

    protected function foreignNote(): ZzGatewayNote
    {
        return inTenant(NoerdTenant::factory()->create()->id, fn(): ZzGatewayNote => ZzGatewayNote::create(['title' => 'Foreign']));
    }
}

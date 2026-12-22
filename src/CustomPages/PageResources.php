<?php

declare(strict_types=1);

namespace Noerd\CustomPages;

use Illuminate\Support\Facades\Route;
use Noerd\Http\ResourceRoutes;
use Noerd\Presenters\DetailPresenter;
use Noerd\Presenters\LinkResolver;
use Noerd\Resources\Operation;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;

/**
 * Where a custom page lists and writes the records of a resource, only what the person may do.
 */
final class PageResources
{
    /** Stands in an address for the id of the record. */
    private const ID = ':id';

    public function __construct(
        private readonly ResourceRegistry $resourceRegistry,
        private readonly ResourceGateway $resourceGateway,
    ) {}

    /**
     * @param  list<class-string<Resource>>  $classes
     * @return array<string, array{list: string|null, create: string|null, update: string|null, delete: string|null, actions: array<string, array{url: string, confirm: string|null, destructive: bool, dialog: bool}>}>
     */
    public function of(array $classes, ResourceContext $context): array
    {
        $resources = [];

        foreach ($classes as $class) {
            $key = $this->resourceRegistry->keyOf($class);
            $resources[$key] = $this->endpoints($this->resourceRegistry->get($key), $context);
        }

        return $resources;
    }

    /**
     * @return array{list: string|null, create: string|null, update: string|null, delete: string|null, actions: array<string, array{url: string, confirm: string|null, destructive: bool, dialog: bool}>}
     */
    private function endpoints(Resource $resource, ResourceContext $context): array
    {
        $base = ResourceRoutes::baseOf($resource->key());
        $writes = $resource->opensDetail($context->channel) !== false;

        $url = fn(string $route, Operation $operation, bool $open, array $arguments = []): ?string => $open && $base !== null
            && DetailPresenter::offers($resource, $operation, $context)
                ? $this->url("{$base}.{$route}", $arguments)
                : null;

        return [
            'list' => $url('index', Operation::List, $resource->opensList($context->channel) !== false),
            'create' => $url('store', Operation::Create, $writes),
            'update' => $url('update', Operation::Update, $writes, ['modelId' => self::ID]),
            'delete' => $url('destroy', Operation::Delete, $writes, ['modelId' => self::ID]),
            'actions' => $base === null ? [] : $this->actions($resource, $base, $context),
        ];
    }

    /**
     * @return array<string, array{url: string, confirm: string|null, destructive: bool, dialog: bool}>
     */
    private function actions(Resource $resource, string $base, ResourceContext $context): array
    {
        $actions = [];

        foreach ($this->resourceGateway->actions($resource->key(), $context) as $action) {
            if (! $resource->permitsAction($action, $context)) {
                continue;
            }

            $url = match (true) {
                $action->opensDialog() => $action->needsRecord
                    ? $this->url("{$base}.dialog", ['modelId' => self::ID, 'dialog' => $action->name])
                    : $this->url("{$base}.type-dialog", ['dialog' => $action->name]),
                $action->needsRecord => $this->url("{$base}.action", ['modelId' => self::ID, 'action' => $action->name]),
                default => $this->url("{$base}.bulk", ['action' => $action->name]),
            };

            if ($url !== null) {
                $actions[$action->name] = [
                    'url' => $url,
                    'confirm' => $action->confirm === null ? null : __($action->confirm),
                    'destructive' => $action->destructive,
                    'dialog' => $action->opensDialog(),
                ];
            }
        }

        return $actions;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function url(string $route, array $arguments): ?string
    {
        return Route::has($route) ? LinkResolver::url($route, $arguments) : null;
    }
}

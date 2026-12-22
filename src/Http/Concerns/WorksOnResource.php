<?php

declare(strict_types=1);

namespace Noerd\Http\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Helpers\TenantHelper;
use Noerd\Resources\Answer;
use Noerd\Resources\Resource;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceLayoutResolver;
use Noerd\Resources\ResourceRegistry;

/**
 * @internal
 */
trait WorksOnResource
{
    private readonly string $resource;

    public function __construct(string $resource, private readonly Request $request, private readonly string $route)
    {
        $this->resource = app(ResourceRegistry::class)->keyOf($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function scope(): array
    {
        $scope = [];

        foreach ($this->yamlScopes() as $name) {
            $value = $this->request->query($name);

            if (is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, is_scalar(...)) === $value) {
                $scope[$name] = $value;
            }

            if (is_scalar($value) && (string) $value !== '') {
                $scope[$name] = ctype_digit((string) $value) ? (int) $value : (string) $value;
            }
        }

        return $scope;
    }

    public function key(): string
    {
        return $this->resource;
    }

    public function definition(): Resource
    {
        return app(ResourceRegistry::class)->get($this->resource);
    }

    /**
     * @return array<string, mixed>
     */
    private function detailYaml(): array
    {
        $resource = $this->definition();
        $component = $resource->detailYaml();

        if ($component === null) {
            return [];
        }

        $modelId = $this->request->route('modelId') ?? $this->request->input('modelId');

        $modelId = is_scalar($modelId) && (string) $modelId !== '' ? (string) $modelId : null;
        $query = $this->request->query();
        $layout = StaticConfigHelper::getComponentFields($component, $resource->modelClass());

        return $resource->screenLayout(app(ResourceLayoutResolver::class)->withRules($resource, $layout, $query, $modelId), $query, $modelId);
    }

    /**
     * The gateway judges read-only fields itself: nothing the browser sends is trusted.
     *
     * @param  array<string, mixed>  $layout
     */
    private function contextOf(?array $layout): ResourceContext
    {
        return new ResourceContext(
            (int) TenantHelper::currentTenantId(),
            ResourceContext::SCREEN,
            layout: $layout,
            user: NoerdAuth::user(),
        );
    }

    private function gateway(): ResourceGateway
    {
        return app(ResourceGateway::class);
    }

    private function resourceOffers(string $action, ?ResourceContext $context = null): bool
    {
        foreach ($this->gateway()->actions($this->resource, $context ?? $this->contextOf(null)) as $offered) {
            if ($offered->name === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Answer>  $answers
     */
    private function flashDownloads(array $answers): void
    {
        if (($downloads = Answer::downloadsOf($answers)) !== []) {
            Inertia::flash('downloads', $downloads);
        }
    }

    private function answer(RedirectResponse|string|null $result): RedirectResponse
    {
        if (is_string($result)) {
            Inertia::flash('message', $result);
        }

        return $result instanceof RedirectResponse ? $result : back();
    }
}

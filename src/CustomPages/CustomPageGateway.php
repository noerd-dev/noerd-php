<?php

declare(strict_types=1);

namespace Noerd\CustomPages;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Noerd\Data\ScreenAccess;
use Noerd\Exceptions\CustomPageNotFoundException;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Definition\ScreenChannels;
use Noerd\Resources\Gateway\StepRunner;
use Noerd\Resources\Gateway\ValidatesInput;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceGateway;
use Noerd\Resources\ResourceRegistry;
use Noerd\Services\CustomPageDirectoryService;
use Noerd\Services\ResourceContextService;
use Noerd\Services\ScreenAccessService;

/**
 * The one way into a custom page on every channel: access, record, permission, validation and transaction of its tools.
 */
final class CustomPageGateway
{
    use ValidatesInput;

    public function __construct(
        private readonly CustomPageDirectoryService $customPageDirectoryService,
        private readonly ScreenAccessService $screenAccessService,
        private readonly ResourceGateway $resourceGateway,
        private readonly ResourceRegistry $resourceRegistry,
        private readonly ResourceContextService $resourceContextService,
        private readonly StepRunner $stepRunner,
    ) {}

    /**
     * Whether the `access:` of a page without a record already narrows its writing tools: administrators, or the person's own data.
     */
    public static function guardsWritesByAccess(?ScreenAccess $rule): bool
    {
        return $rule !== null && ($rule->admin || $rule->profile);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{custom: CustomPage, record: Model|null, props: array<string, mixed>}
     *
     * @throws CustomPageNotFoundException
     * @throws AuthorizationException
     */
    public function open(string $key, ResourceContext $context, int|string|null $recordId = null, array $query = []): array
    {
        $custom = $this->enter($key, $context);
        $record = $this->record($custom, $context, $recordId);

        $props = $this->resourceContextService->run($context->nested(), fn(): array => $custom->props($record, $query));

        return ['custom' => $custom, 'record' => $record, 'props' => $props];
    }

    /**
     * The tools the person may call on the channel.
     *
     * @return array<string, CustomPageTool>
     *
     * @throws CustomPageNotFoundException
     * @throws AuthorizationException
     */
    public function tools(string $key, ResourceContext $context): array
    {
        $custom = $this->enter($key, $context);

        return array_filter($custom->tools(), fn(CustomPageTool $tool): bool => $this->permits($custom, $tool, $context));
    }

    /**
     * Run a tool through the one pipeline of steps: a tool that is not read-only in one transaction.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws CustomPageNotFoundException
     * @throws AuthorizationException
     */
    public function run(string $key, string $name, ResourceContext $context, int|string|null $recordId = null, array $input = []): ToolAnswer
    {
        $custom = $this->enter($key, $context);
        $tool = $custom->tools()[$name] ?? null;

        if ($tool === null || ! $tool->runsOn($context->channel)) {
            throw new CustomPageNotFoundException("The custom page [{$key}] offers no tool [{$name}] on the [{$context->channel}] channel.");
        }

        if (! $this->permits($custom, $tool, $context)) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }

        return $this->stepRunner->within($context, function () use ($custom, $tool, $context, $recordId, $input): ToolAnswer {
            $record = $this->record($custom, $context, $recordId);
            self::refuseUndeclared($context, $input, $tool->method->inputs);
            $validated = $tool->method->validated($input);
            $custom->pullAnswer();
            $run = fn(): mixed => $tool->method->call($custom, $record, $validated);
            $value = $tool->readOnly ? $run() : $this->stepRunner->write($run, $validated);
            $answered = $custom->pullAnswer();
            $message = $answered['message'] ?? $tool->message;

            return new ToolAnswer($value, $message === null ? null : __($message), $answered['url'] ?? null);
        });
    }

    /**
     * Whether the YAML of the custom page names the channel, whoever asks.
     */
    public function opensOn(string $key, string $channel): bool
    {
        try {
            $path = $this->pathOf($this->customPageDirectoryService->get($key));
        } catch (InvalidArgumentException) {
            return false;
        }

        return $path !== null && in_array($channel, ScreenChannels::of(StaticConfigHelper::parseYamlFile($path), $path), true);
    }

    public function pathOf(CustomPage $custom): ?string
    {
        try {
            return $this->screenAccessService->pathOf('custom', $custom->yaml());
        } catch (LogicException $exception) {
            report($exception);

            return null;
        }
    }

    private function enter(string $key, ResourceContext $context): CustomPage
    {
        if (! $this->opensOn($key, $context->channel)) {
            throw new CustomPageNotFoundException("The custom page [{$key}] does not exist on the [{$context->channel}] channel.");
        }

        $custom = $this->customPageDirectoryService->get($key);
        $rule = $this->screenAccessService->ruleOf('custom', $custom->yaml());

        if (! $this->screenAccessService->allows([$rule], $context->user, $context->tenantId)) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }

        return $custom->within($context);
    }

    /**
     * A tool that writes needs the named action it requires and the write permission of the page's record type;
     * without a record it runs only with a `requires:` or on a page of administrators or of the person's own data.
     */
    private function permits(CustomPage $custom, CustomPageTool $tool, ResourceContext $context): bool
    {
        if (! $tool->runsOn($context->channel)) {
            return false;
        }

        $user = $context->user;

        if ($user === null || ! $context->mayPerform($tool->requires)) {
            return false;
        }

        if ($tool->readOnly) {
            return true;
        }

        $resource = $custom->resource();

        if ($resource !== null) {
            return AccessHelper::canWriteObjectAs($user, $context->tenantId, $this->resourceRegistry->get($this->resourceRegistry->keyOf($resource))->modelClass());
        }

        return $tool->requires !== null || self::guardsWritesByAccess($this->screenAccessService->ruleOf('custom', $custom->yaml()));
    }

    private function record(CustomPage $custom, ResourceContext $context, int|string|null $recordId): ?Model
    {
        $resource = $custom->resource();

        if ($resource === null) {
            return null;
        }

        if ($recordId === null || $recordId === '') {
            throw new CustomPageNotFoundException("The custom page [{$custom::key()}] needs the record it shows.");
        }

        return $this->resourceGateway->get($this->resourceRegistry->keyOf($resource), $context->nested(), $recordId);
    }
}

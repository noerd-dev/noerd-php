<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use Noerd\Exceptions\DialogNotFoundException;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Resources\Definition\DialogFields;
use Noerd\Resources\Definition\ResourceDirectory;
use Noerd\Resources\Gateway\StepRunner;
use Noerd\Services\ScreenAccessService;

/**
 * The one way into a dialog without a resource on every channel: its dialog YAML decides who may run it and where.
 */
final class DialogGateway
{
    public function __construct(
        private readonly ResourceDirectory $resourceDirectory,
        private readonly ScreenAccessService $screenAccessService,
        private readonly ResourceGateway $resourceGateway,
        private readonly StepRunner $stepRunner,
    ) {}

    /**
     * @throws DialogNotFoundException
     */
    public function dialog(string $name): Dialog
    {
        $class = $this->resourceDirectory->standaloneDialog($name) ?? throw new DialogNotFoundException("There is no dialog [{$name}] without a resource.");

        return app($class);
    }

    /**
     * Whether its dialog YAML names the channel, whoever asks; never the REST API.
     */
    public function opensOn(string $name, string $channel): bool
    {
        if (! ResourceContext::runsSteps($channel)) {
            return false;
        }

        try {
            return StaticConfigHelper::opensOn('dialog', $this->dialog($name)->yaml(), $channel) === true;
        } catch (DialogNotFoundException|LogicException) {
            return false;
        }
    }

    /**
     * Whether the person of the call may run the dialog on its channel.
     */
    public function offers(string $name, ResourceContext $context): bool
    {
        try {
            $this->enter($name, $context);
        } catch (DialogNotFoundException|AuthorizationException) {
            return false;
        }

        return true;
    }

    /**
     * Its input on the channel of the call.
     *
     * @return list<Field>
     *
     * @throws DialogNotFoundException
     * @throws AuthorizationException
     */
    public function fields(string $name, ResourceContext $context): array
    {
        return DialogFields::forDialog($this->enter($name, $context)->yaml(), $context->channel);
    }

    /**
     * What its form starts with and why it cannot run now (null while it can).
     *
     * @param  array<string, mixed>  $arguments  the query it was opened with, start values only
     * @return array{values: array<string, mixed>, unavailable: string|null}
     *
     * @throws DialogNotFoundException
     * @throws AuthorizationException
     */
    public function open(string $name, ResourceContext $context, array $arguments = []): array
    {
        $dialog = $this->enter($name, $context);

        return $this->within($context, fn(): array => [
            'values' => $this->stepRunner->starts($dialog->withArguments($arguments), $context),
            'unavailable' => $dialog->unavailable(null),
        ]);
    }

    /**
     * Run the dialog in one transaction; a dialog that follows is offered as `then` while the person may run it.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DialogNotFoundException
     * @throws AuthorizationException
     */
    public function act(string $name, ResourceContext $context, array $data): Answer
    {
        $dialog = $this->enter($name, $context);

        return $this->resourceGateway->settle($this->within(
            $context,
            fn(): Answer => $this->stepRunner->run($dialog, $context, null, $this->stepRunner->starts($dialog, $context), $data),
        ), $context);
    }

    /**
     * The dialog without a resource that follows another one, as `then`, or null while the person may not run it.
     *
     * @return array{resource: null, dialog: string, id: null, arguments: array<string, mixed>}|null
     */
    public function follow(DialogCall $next, ResourceContext $context): ?array
    {
        $name = $next->dialog::name();

        if ($next->recordId !== null || ! $this->offers($name, $context)) {
            return null;
        }

        return ['resource' => null, 'dialog' => $name, 'id' => null, 'arguments' => $next->arguments];
    }

    /**
     * @throws DialogNotFoundException
     * @throws AuthorizationException
     */
    private function enter(string $name, ResourceContext $context): Dialog
    {
        if (! $this->opensOn($name, $context->channel)) {
            throw new DialogNotFoundException("The dialog [{$name}] does not exist on the [{$context->channel}] channel.");
        }

        $dialog = $this->dialog($name);
        $user = $context->user;

        if ($user === null
            || ! $this->screenAccessService->allows([$this->screenAccessService->ruleOf('dialog', $dialog->yaml())], $user, $context->tenantId)
            || ! $context->mayPerform($dialog->spec()['requires'] ?? null)) {
            throw new AuthorizationException(__('This action is unauthorized.'));
        }

        return $dialog->actingAs($user);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    private function within(ResourceContext $context, Closure $work): mixed
    {
        return $this->stepRunner->within($context, $work);
    }
}

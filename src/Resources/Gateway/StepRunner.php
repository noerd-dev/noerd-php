<?php

declare(strict_types=1);

namespace Noerd\Resources\Gateway;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Noerd\Resources\Answer;
use Noerd\Resources\Dialog;
use Noerd\Resources\RefusesResourceOperation;
use Noerd\Resources\ResourceContext;
use Noerd\Resources\ResourceRefusedException;
use Noerd\Resources\Step;
use Noerd\Services\ResourceContextService;
use Noerd\Services\TenantContextService;
use Noerd\Uploads\FieldUploads;

/**
 * The one pipeline of everything that runs for a person — records, steps, custom-page tools, settings: tenant, transaction, refusal.
 *
 * @internal
 */
final class StepRunner
{
    use ValidatesInput;

    public function __construct(
        private readonly DialogInput $dialogInput,
        private readonly ResourceContextService $resourceContextService,
    ) {}

    /**
     * Run the work in the tenant of the call as its person; a refusal of the domain becomes a ResourceRefusedException.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function within(ResourceContext $context, Closure $work): mixed
    {
        return TenantContextService::run($context->tenantId, function () use ($context, $work): mixed {
            try {
                return $this->resourceContextService->run($context->nested(), $work);
            } catch (RefusesResourceOperation $refusal) {
                throw new ResourceRefusedException($refusal->getMessage(), 0, $refusal);
            }
        });
    }

    /**
     * Run a write in one transaction; the uploads it took are discarded once it is done.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @param  array<string, mixed>  $validated
     * @return TReturn
     */
    public function write(Closure $work, array $validated = []): mixed
    {
        $result = DB::transaction($work);
        FieldUploads::discard($validated);

        return $result;
    }

    /**
     * What a dialog starts with: the record, the YAML defaults, then its own.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function starts(Step $step, ResourceContext $context, ?Model $record = null, array $values = []): array
    {
        return $step instanceof Dialog
            ? [...$values, ...$this->dialogInput->defaults($step->yaml(), $context), ...$step->defaults($record)]
            : [];
    }

    /**
     * @param  array<string, mixed>  $starts
     * @param  array<string, mixed>  $data
     *
     * @throws ResourceRefusedException while the step is unavailable
     * @throws ValidationException
     */
    public function run(Step $step, ResourceContext $context, ?Model $record, array $starts, array $data): Answer
    {
        if (($reason = $step->unavailable($record)) !== null) {
            throw new ResourceRefusedException($reason);
        }

        if (! $step instanceof Dialog) {
            self::refuseUndeclared($context, $data, []);
        }

        $validated = $step instanceof Dialog ? $this->dialogInput->validated($step->yaml(), $context, $starts, $data) : [];

        return $this->write(fn(): Answer => $step->run($record, $validated), $validated);
    }
}

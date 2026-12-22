<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Noerd\Models\NoerdUser;
use Noerd\Resources\Definition\BoundMethod;
use ReflectionMethod;

/**
 * A step on a resource beyond create, update and delete, named after its class.
 */
abstract class Step
{
    /**
     * Left out only by a dialog that stands alone: its dialog YAML then decides who may run it and where.
     *
     * @var class-string<Resource>
     */
    protected string $resource;

    protected Operation $permission = Operation::Update;

    /** Whether a list offers it for the ticked records (it runs once per record). */
    protected bool $bulk = false;

    protected bool $destructive = false;

    /** Asks before it runs: the question, or true for "Are you sure?". */
    protected bool|string $confirm = false;

    /** A named action the person needs besides `$permission`. */
    protected ?string $requires = null;

    /**
     * The channels it runs on; null runs on every channel its screens open.
     *
     * @var list<string>|null
     */
    protected ?array $channels = null;

    private ?DialogCall $next = null;

    private ?NoerdUser $user = null;

    /** @var array<string, mixed> */
    private array $arguments = [];

    private ?Answer $answer = null;

    abstract public function description(): string;

    /** @internal */
    final public static function name(): string
    {
        return Str::snake(class_basename(static::class));
    }

    /** @internal */
    final public function actingAs(?NoerdUser $user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $arguments
     */
    final public function withArguments(array $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    /**
     * @internal
     *
     * @return class-string<Resource>
     *
     * @throws LogicException
     */
    final public function resource(): string
    {
        return $this->hasResource() ? $this->resource : throw new LogicException(sprintf('%s names no $resource: an action and a lookup always belong to a resource.', static::class));
    }

    /** @internal */
    final public function hasResource(): bool
    {
        return isset($this->resource);
    }

    /**
     * The step in the shape of a resource action.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    final public function spec(): array
    {
        return array_filter([
            'description' => $this->description(),
            'permission' => $this->permission->value,
            'record' => $this->needsRecord(),
            'destructive' => $this->destructive,
            'bulk' => $this->bulk,
            'confirm' => $this->confirmation(),
            'requires' => $this->requires,
            'dialog' => $this->yaml(),
            'channels' => $this->channels,
            'class' => static::class,
        ], fn(mixed $value): bool => $value !== null && $value !== false && $value !== []);
    }

    /** @internal */
    public function yaml(): ?string
    {
        return null;
    }

    /**
     * The question a screen asks before it runs, or null.
     *
     * @internal
     */
    final public function confirmation(): ?string
    {
        return match (true) {
            $this->confirm === true => 'Are you sure?',
            is_string($this->confirm) && $this->confirm !== '' => $this->confirm,
            default => null,
        };
    }

    /** @internal */
    final public function destructive(): bool
    {
        return $this->destructive;
    }

    /** @internal */
    final public function needsRecord(): bool
    {
        return $this->handler()->record !== null;
    }

    /**
     * Why the step cannot run now, or null while it can.
     */
    public function unavailable(?Model $record): ?string
    {
        return null;
    }

    /**
     * The start values of its dialog on top of the YAML defaults.
     *
     * @return array<string, mixed>
     */
    public function defaults(?Model $record): array
    {
        return [];
    }

    /**
     * @internal
     *
     * @throws LogicException for a step without a `handle()` the channels can run
     */
    final public function handler(): BoundMethod
    {
        if (! method_exists($this, 'handle')) {
            throw new LogicException(static::class . ' has no handle() method.');
        }

        $handler = BoundMethod::of(new ReflectionMethod($this, 'handle'));

        if ($handler->returns !== 'void') {
            throw new LogicException(static::class . '::handle() returns nothing (void): tell the person with $this->answer().');
        }

        if ($this instanceof Action && ($handler->inputs !== [] || $handler->takesData())) {
            throw new LogicException(static::class . ' is an action, so handle() takes the record and services only: a step with input is a dialog.');
        }

        return $handler;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $validated
     */
    final public function run(?Model $record, array $validated): Answer
    {
        $this->answer = null;
        $this->next = null;
        $this->handler()->call($this, $record, $validated);
        $answer = $this->answer ?? new Answer();

        return new Answer($answer->message, $answer->record, $answer->data, $answer->counts, $answer->lines, $answer->url, $record, $this->next, file: $answer->file);
    }

    /**
     * Tell the person once what the step did; without it the screen only reads again.
     *
     * @param  string|null  $message  the text, or the translation key `$counts` fill in
     * @param  Model|null  $record  the record the screen goes on to
     * @param  array<string, mixed>  $data  facts for a machine client
     * @param  array<string, int>  $counts  summed up over the records of a bulk run
     * @param  list<array{label: string, value: string, secret?: bool}>  $lines  shown once on the screen
     * @param  string|null  $url  where the screen goes on to when it is no record
     * @param  Download|null  $file  the file the person gets
     */
    final protected function answer(?string $message = null, ?Model $record = null, array $data = [], array $counts = [], array $lines = [], ?string $url = null, ?Download $file = null): void
    {
        $this->answer = new Answer($message, $record, $data, $counts, $lines, $url, file: $file);
    }

    /** @internal */
    final protected function followWith(DialogCall $next): void
    {
        $this->next = $next;
    }

    /**
     * An argument the dialog was opened with. A start value only, never trusted as input.
     */
    protected function argument(string $key): mixed
    {
        return $this->arguments[$key] ?? null;
    }

    protected function user(): ?NoerdUser
    {
        return $this->user;
    }
}

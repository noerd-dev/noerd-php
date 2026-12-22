<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Noerd\Enums\Profile;
use Noerd\Models\NoerdLanguage;
use Noerd\Resources\Action;
use Noerd\Resources\Answer;
use Noerd\Resources\Attributes\Input;
use Noerd\Resources\Core\NoerdLanguageResource;
use Noerd\Resources\Definition\BoundMethod;
use Noerd\Resources\Field;
use Noerd\Services\FeatureRegistryService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

abstract class ZzStepAction extends Action
{
    protected string $resource = NoerdLanguageResource::class;

    public function description(): string
    {
        return 'Zz.';
    }
}

enum ZzStepPriority: int
{
    case Low = 1;
    case High = 2;
}

it('binds the record, a service, inputs and the whole input by the signature', function (): void {
    $target = new class {
        public function handle(NoerdLanguage $language, FeatureRegistryService $features, #[Input('How many.', min: 1)] int $maxCount, Profile $role, ?Carbon $changedAt = null, string $way = 'left', array $data = []): array
        {
            return [$language->code, $features::class, $maxCount, $role, $changedAt?->toDateString(), $way, $data];
        }
    };

    $method = BoundMethod::of(new ReflectionMethod($target, 'handle'));
    $sent = ['max_count' => '3', 'role' => 'ADMIN', 'changed_at' => '2026-03-01'];

    expect($method->record)->toBe(NoerdLanguage::class)
        ->and($method->takesData())->toBeTrue()
        ->and(array_map(fn(Field $field): string => $field->name, $method->inputs))->toBe(['max_count', 'role', 'changed_at', 'way'])
        ->and($method->rules()['max_count'])->toContain('required', 'min:1')
        ->and($method->call($target, new NoerdLanguage(['code' => 'de']), $sent))
        ->toBe(['de', FeatureRegistryService::class, 3, Profile::Admin, '2026-03-01', 'left', $sent])
        ->and(fn() => $method->call($target, new NoerdLanguage(), ['role' => 'ADMIN']))->toThrow(ValidationException::class);
});

it('binds an int-backed enum from the text a channel sends and refuses an unknown one with a validation error', function (): void {
    $target = new class {
        public function handle(ZzStepPriority $priority): ZzStepPriority
        {
            return $priority;
        }
    };

    $method = BoundMethod::of(new ReflectionMethod($target, 'handle'));
    $validated = $method->validated(['priority' => '2']);

    expect($method->call($target, null, $validated))->toBe(ZzStepPriority::High)
        ->and($method->call($target, null, ['priority' => 1]))->toBe(ZzStepPriority::Low)
        ->and(fn() => $method->validated(['priority' => '7']))->toThrow(ValidationException::class)
        ->and(fn() => $method->call($target, null, ['priority' => '7']))->toThrow(ValidationException::class)
        ->and(fn() => $method->call($target, null, ['priority' => '2.5']))->toThrow(ValidationException::class);
});

it('refuses an action whose handle() breaks the contract', function (Action $action, string $message): void {
    expect(fn() => $action->handler())->toThrow(LogicException::class, $message);
})->with([
    'a return value' => [fn() => new class extends ZzStepAction {
        public function handle(): array
        {
            return [];
        }
    }, 'returns nothing (void)'],
    'input' => [fn() => new class extends ZzStepAction {
        public function handle(string $note): void {}
    }, 'a step with input is a dialog'],
    'a nullable record' => [fn() => new class extends ZzStepAction {
        public function handle(?NoerdLanguage $language): void {}
    }, 'never null'],
    'no handle()' => [fn() => new class extends ZzStepAction {}, 'has no handle()'],
]);

it('asks the question it names, or the standard one', function (bool|string $confirm, ?string $question): void {
    $action = new class ($confirm) extends ZzStepAction {
        public function __construct(protected bool|string $confirm) {}

        public function handle(): void {}
    };

    expect($action->confirmation())->toBe($question);
})->with([
    'its own' => ['Close it for good?', 'Close it for good?'],
    'the standard one' => [true, 'Are you sure?'],
    'none' => [false, null],
    'an empty one' => ['', null],
]);

it('says nothing without answer(), and only the last answer counts', function (): void {
    $action = new class extends ZzStepAction {
        public bool $speaks = false;

        public function handle(): void
        {
            if ($this->speaks) {
                $this->answer('First.');
                $this->answer('Second.', data: ['id' => 7]);
            }
        }
    };

    expect($action->run(null, [])->isSilent())->toBeTrue();

    $action->speaks = true;

    expect($action->run(null, [])->toArray())->toBe(['id' => 7, 'message' => 'Second.']);

    $action->speaks = false;

    expect($action->run(null, [])->isSilent())->toBeTrue();
});

it('sums up the counts of a bulk run in one sentence', function (): void {
    $booked = fn(int $booked): Answer => new Answer(':booked booked, :skipped skipped.', counts: ['booked' => $booked, 'skipped' => 1 - $booked]);
    $added = fn(int $count): Answer => new Answer('{0} None.|{1} One row.|[2,*] :count rows.', counts: ['added' => $count]);

    expect(Answer::textOf([$booked(1), $booked(0), $booked(1)]))->toBe('2 booked, 1 skipped.')
        ->and(Answer::textOf([$added(2), $added(3)]))->toBe('5 rows.')
        ->and(Answer::textOf([$added(0)]))->toBe('None.')
        ->and(Answer::textOf([new Answer('A.'), new Answer('A.')]))->toBe('A.')
        ->and(Answer::textOf([new Answer('A.'), new Answer('B.')]))->toBe('Done for 2 records.')
        ->and(Answer::textOf([new Answer()]))->toBeNull();
});

<?php

declare(strict_types=1);

use Noerd\Resources\Gateway\ValidatesInput;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('keeps the rows of a list in the order they were sent', function (): void {
    $validator = new class {
        use ValidatesInput;

        public function run(array $data, array $rules): array
        {
            return $this->validate($data, $rules);
        }
    };

    $validated = $validator->run(
        ['leads' => [['name' => 'a'], ['name' => 'b'], ['name' => 'c'], ['email' => 'd@example.test'], ['name' => 'e']], 'note' => 'x'],
        ['leads' => ['required', 'array'], 'leads.*.name' => ['nullable', 'string'], 'leads.*.email' => ['nullable', 'string'], 'note' => ['nullable', 'string']],
    );

    expect(array_keys($validated['leads']))->toBe([0, 1, 2, 3, 4])
        ->and($validated['leads'][3])->toBe(['email' => 'd@example.test'])
        ->and(array_keys($validated))->toBe(['leads', 'note']);
});

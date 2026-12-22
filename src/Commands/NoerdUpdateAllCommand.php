<?php

declare(strict_types=1);

namespace Noerd\Commands;

use Illuminate\Console\Command;
use Noerd\Commands\Concerns\RequiresNoerdInstallation;
use Throwable;

/** @internal */
class NoerdUpdateAllCommand extends Command
{
    use RequiresNoerdInstallation;

    private const CORE = 'noerd:update';

    private const SCHEMA = 'noerd:schema';

    protected $signature = 'noerd:update-all
        {--force : Overwrite the published YAML copies (lists, details, settings) without asking}
        {--reset-navigation : Replace every navigation with its template (forwarded to every command that knows the option)}
        {--dry-run : Only list what the core update would change, write nothing}
        {--build : Run npm build after the core noerd:update}
        {--except=* : Skip a command; module key or full name (--except=sales, --except=noerd:update, --except=schema)}';

    protected $description = 'Run noerd:update and every installed module\'s noerd:update-{module} command, then write the YAML schema';

    public function handle(): int
    {
        if (! $this->ensureNoerdInstalled()) {
            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->call(self::CORE, ['--dry-run' => true]);
        }

        $discovered = $this->discover();
        $unknown = array_diff($this->excepted(), $discovered, [self::SCHEMA]);

        if ($unknown !== []) {
            $this->error('--except names no update command: ' . implode(', ', $unknown) . '. Nothing was updated.');

            return self::FAILURE;
        }

        [$queue, $skipped] = $this->partition($discovered);

        if ($queue === []) {
            $this->warn('No noerd update commands found.');

            return self::SUCCESS;
        }

        $writesSchema = ! $this->schemaIsExcepted();

        $this->info('The following update commands will run:');
        foreach ($queue as $name) {
            $this->line('  - ' . $name);
        }
        if ($writesSchema) {
            $this->line('  - ' . self::SCHEMA);
        } else {
            $skipped[] = self::SCHEMA;
        }
        foreach ($skipped as $name) {
            $this->line("  <comment>- {$name} (skipped)</comment>");
        }

        if (! $this->option('force') && ! $this->confirmWithoutForce(count($queue))) {
            $this->line('Aborted.');

            return self::SUCCESS;
        }

        $results = [];
        foreach ($queue as $name) {
            $this->newLine();
            $this->line('<fg=cyan>── ' . $name . ' ' . str_repeat('─', max(0, 60 - mb_strlen($name))) . '</>');
            $results[$name] = $this->runUpdate($name);
        }

        if ($writesSchema) {
            $this->newLine();
            $this->line('<fg=cyan>── ' . self::SCHEMA . ' ' . str_repeat('─', max(0, 60 - mb_strlen(self::SCHEMA))) . '</>');
            $results[self::SCHEMA] = $this->runUpdate(self::SCHEMA);
        }

        return $this->summarize($results, $skipped);
    }

    /**
     * @return array<int, string>
     */
    private function discover(): array
    {
        $names = [];

        foreach ($this->getApplication()->all() as $name => $command) {
            // all() is keyed by name and by every alias.
            if ($name !== $command->getName()) {
                continue;
            }

            if ($name === $this->getName()) {
                continue;
            }

            if ($name !== self::CORE && ! str_starts_with($name, 'noerd:update-')) {
                continue;
            }

            $names[] = $name;
        }

        $core = in_array(self::CORE, $names, true) ? [self::CORE] : [];
        // Module updates are order-independent; they are sorted for a reproducible run.
        $modules = array_values(array_diff($names, $core));
        sort($modules);

        return array_merge($core, $modules);
    }

    private function schemaIsExcepted(): bool
    {
        return in_array(self::SCHEMA, $this->excepted(), true);
    }

    /**
     * @return list<string>
     */
    private function excepted(): array
    {
        return array_values(array_map(
            static fn(string $value): string => match (true) {
                str_contains($value, ':') => $value,
                $value === 'schema' => self::SCHEMA,
                default => 'noerd:update-' . $value,
            },
            (array) $this->option('except'),
        ));
    }

    /**
     * @param  array<int, string>  $names
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function partition(array $names): array
    {
        $except = $this->excepted();

        return [
            array_values(array_diff($names, $except)),
            array_values(array_intersect($names, $except)),
        ];
    }

    /**
     * Without --force every sub-command asks per file, so the run asks once up front.
     */
    private function confirmWithoutForce(int $queueSize): bool
    {
        $this->warn('Without --force every command asks per existing YAML file (default: skip),');
        $this->warn('and under --no-interaction all existing files are skipped — only missing files are copied.');
        $this->warn('Navigations and config files are never overwritten (see --reset-navigation).');

        if (! $this->input->isInteractive()) {
            return true;
        }

        return $this->confirm("Run these {$queueSize} update commands now?", true);
    }

    /**
     * @return array{status: string, message: string}
     */
    private function runUpdate(string $name): array
    {
        $parameters = [];

        if ($name !== self::SCHEMA && $this->option('force')) {
            $parameters['--force'] = true;
        }

        // Only noerd:update defines --build; a module command would throw.
        if ($name === self::CORE && $this->option('build')) {
            $parameters['--build'] = true;
        }

        if ($this->option('reset-navigation') && $this->getApplication()->find($name)->getDefinition()->hasOption('reset-navigation')) {
            $parameters['--reset-navigation'] = true;
        }

        try {
            // call() forwards --no-interaction, --quiet and --verbose and shares this output.
            $exitCode = $this->call($name, $parameters);
        } catch (Throwable $e) {
            $this->error("{$name} failed: " . $e->getMessage());

            return ['status' => 'failed', 'message' => $e->getMessage()];
        }

        return $exitCode === self::SUCCESS
            ? ['status' => 'updated', 'message' => '']
            : ['status' => 'failed', 'message' => 'exit code ' . $exitCode];
    }

    /**
     * @param  array<string, array{status: string, message: string}>  $results
     * @param  array<int, string>  $skipped
     */
    private function summarize(array $results, array $skipped): int
    {
        $rows = [];
        foreach ($results as $name => $result) {
            $rows[] = [
                $name,
                $result['status'] === 'updated' ? '<info>updated</info>' : '<error>failed</error>',
                $result['message'],
            ];
        }
        foreach ($skipped as $name) {
            $rows[] = [$name, '<comment>skipped</comment>', '--except'];
        }

        $failed = array_filter($results, static fn(array $result): bool => $result['status'] === 'failed');

        $this->newLine();
        $this->info('Update summary:');
        $this->table(['Command', 'Result', 'Details'], $rows);
        $this->line(sprintf(
            '%d updated, %d failed, %d skipped.',
            count($results) - count($failed),
            count($failed),
            count($skipped),
        ));

        if ($failed !== []) {
            $this->error('Some update commands failed: ' . implode(', ', array_keys($failed)));

            return self::FAILURE;
        }

        $this->info('All noerd modules updated.');

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Lint\ConfigLinter;
use Noerd\Lint\GlobalScopeBypassLinter;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->modulesDir = 'storage/framework/testing/zz-scope-modules';
    File::deleteDirectory(base_path($this->modulesDir));
    config(['noerd.generators.modules_path' => $this->modulesDir]);
});

afterEach(function (): void {
    File::deleteDirectory(base_path($this->modulesDir));
});

it('reports every withoutGlobalScopes() call and every lifted tenant scope of a module as an error', function (): void {
    File::ensureDirectoryExists(base_path("{$this->modulesDir}/zzmod/src/Services"));
    File::put(base_path("{$this->modulesDir}/zzmod/src/Services/ZzService.php"), <<<'PHP'
        <?php

        // Order::withoutGlobalScopes() in a comment counts for nothing.
        $text = 'withoutGlobalScopes()';
        $orders = Order::withoutGlobalScopes()->get();
        $order = $query->withoutGlobalScopes([TenantScope::class])->first();
        $kept = $query->withoutGlobalScope(SoftDeletingScope::class)->get();
        $all = Order::query()->withoutGlobalScope(TenantScope::class)->get();
        $qualified = $query->withoutGlobalScope( \Noerd\Scopes\TenantScope::class )->get();
        PHP);

    $issues = collect(app(GlobalScopeBypassLinter::class)->lint())
        ->filter(fn(array $issue): bool => str_contains($issue['file'], 'zz-scope-modules'));

    expect($issues->pluck('location')->all())->toBe(['line 5', 'line 6', 'line 8', 'line 9'])
        ->and($issues->last()['message'])->toBe(GlobalScopeBypassLinter::TENANT_SCOPE_MESSAGE)
        ->and($issues->pluck('severity')->unique()->all())->toBe([ConfigLinter::ERROR])
        ->and($issues->first()['message'])->toContain('ofTenant(')->toContain('acrossTenants()')->toContain('TenantContextService::run()');
});

it('leaves the core alone where it lies among the modules', function (): void {
    File::ensureDirectoryExists(base_path("{$this->modulesDir}/zzmod/src"));
    symlink(dirname(__DIR__, 2), base_path("{$this->modulesDir}/zzcore"));

    $directories = (new ReflectionMethod(GlobalScopeBypassLinter::class, 'directories'))->invoke(app(GlobalScopeBypassLinter::class));
    File::delete(base_path("{$this->modulesDir}/zzcore"));

    expect($directories)->toContain(base_path("{$this->modulesDir}/zzmod/src"))
        ->not->toContain(base_path("{$this->modulesDir}/zzcore/src"));
});

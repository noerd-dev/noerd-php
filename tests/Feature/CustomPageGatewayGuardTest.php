<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

function zzCustomPageSource(string $body, string $parent = 'CustomPage'): string
{
    return <<<PHP
        <?php

        namespace Zz\\Guard\\CustomPages;

        use Illuminate\\Http\\Request;
        use Illuminate\\Support\\Facades\\DB;
        use Illuminate\\Support\\Str;
        use Noerd\\CustomPages\\CustomPage;
        use Noerd\\Models\\NoerdLanguage;
        use Noerd\\Models\\NoerdLanguage as Language;

        final class ZzGuardedPage extends {$parent}
        {
            public function note(Request \$request)
            {
                {$body}
            }
        }
        PHP;
}

beforeEach(function (): void {
    $this->directory = storage_path('framework/testing/zz-gateway-guard-' . getmypid());
    File::deleteDirectory($this->directory);
    File::ensureDirectoryExists($this->directory . '/CustomPages');
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

it('accepts a page that goes through a resource, and any class that is no custom page', function (string $source): void {
    File::put($this->directory . '/CustomPages/ZzGuardedPage.php', $source);

    expect(fn() => assertCustomPagesUseGateway($this->directory))->not->toThrow(AssertionFailedError::class);
})->with([
    'a page that asks a resource' => [fn(): string => zzCustomPageSource(<<<'PHP'
        // NoerdLanguage::create([]) in a comment, and 'NoerdLanguage::find(1)' in a string, say nothing.
        $record = NoerdLanguageResource::findOrFail('1');
        $record->update(['name' => 'Zz']);
        $slug = Str::of(NoerdLanguage::CODE_PATTERN)->lower();
        $code = NoerdLanguage::selectedCode();

        return $record->name;
        PHP)],
    'an update of a record the resource answered, whatever another function names its model' => [fn(): string => zzCustomPageSource(<<<'PHP'
        $names = array_map(fn(NoerdLanguage $record): string => $record->name, []);
        $record = NoerdLanguageResource::findOrFail('1');
        $record->update(['name' => 'Zz']);

        return $names;
        PHP)],
    'a class that is no custom page' => [fn(): string => zzCustomPageSource('return NoerdLanguage::find(1);', '\Illuminate\Routing\Controller')],
]);

it('reports a custom page that goes around the gateway', function (string $body, string $reported): void {
    File::put($this->directory . '/CustomPages/ZzGuardedPage.php', zzCustomPageSource($body));

    expect(fn() => assertCustomPagesUseGateway($this->directory))
        ->toThrow(AssertionFailedError::class, $reported);
})->with([
    'a static read' => ['return NoerdLanguage::find(1);', 'CustomPages/ZzGuardedPage.php:16 NoerdLanguage::find()'],
    'a static query' => ['return NoerdLanguage::where("code", "de")->first();', 'NoerdLanguage::where()'],
    'a dynamic where' => ['return NoerdLanguage::whereCode("de")->first();', 'NoerdLanguage::whereCode()'],
    'a create' => ['return NoerdLanguage::create($request->all());', 'NoerdLanguage::create()'],
    'an aliased model' => ['return Language::query()->get();', 'Language::query()'],
    'a full class name' => ['return \Noerd\Models\NoerdLanguage::all();', '\Noerd\Models\NoerdLanguage::all()'],
    'a save' => ['$record->save();', '->save()'],
    'a delete' => ['$record->delete();', '->delete()'],
    'the DB facade' => ['return DB::table("noerd_languages")->get();', 'DB::…()'],
    'an increment' => ['$record->increment("sort");', '->increment()'],
    'a decrement' => ['$record->decrement("sort");', '->decrement()'],
    'a forced fill' => ['$record->forceFill(["name" => "Zz"]);', '->forceFill()'],
    'a write through a relation' => ['$record->entries()->create(["name" => "Zz"]);', '->entries()->create()'],
]);

it('reports an update of a model the page was handed', function (): void {
    File::put($this->directory . '/CustomPages/ZzGuardedPage.php', str_replace(
        'public function note(Request $request)',
        'public function note(NoerdLanguage $record, string $name)',
        zzCustomPageSource('$record->update(["name" => $name]);'),
    ));

    expect(fn() => assertCustomPagesUseGateway($this->directory))
        ->toThrow(AssertionFailedError::class, 'CustomPages/ZzGuardedPage.php:16 $record->update()');
});

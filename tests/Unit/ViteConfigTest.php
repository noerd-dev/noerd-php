<?php

declare(strict_types=1);

use Noerd\Helpers\ViteConfig;
use Noerd\Tests\TestCase;

uses(TestCase::class);

/** The vite.config.js of a fresh Laravel application. */
function zzLaravelViteConfig(): string
{
    return <<<'JS'
        import { defineConfig } from 'vite';
        import laravel from 'laravel-vite-plugin';
        import { bunny } from 'laravel-vite-plugin/fonts';
        import tailwindcss from '@tailwindcss/vite';

        export default defineConfig({
            plugins: [
                laravel({
                    input: ['resources/css/app.css', 'resources/js/app.js'],
                    refresh: true,
                    fonts: [
                        bunny('Instrument Sans', {
                            weights: [400, 500, 600],
                        }),
                    ],
                }),
                tailwindcss(),
            ],
            server: {
                watch: {
                    ignored: ['**/storage/framework/views/**'],
                },
            },
        });

        JS;
}

it('adds noerd to the Vite config of a fresh Laravel application and keeps everything of its own', function (): void {
    $patched = ViteConfig::patch(zzLaravelViteConfig());

    expect($patched)->toBe(<<<'JS'
        import { defineConfig } from 'vite';
        import laravel from 'laravel-vite-plugin';
        import { bunny } from 'laravel-vite-plugin/fonts';
        import tailwindcss from '@tailwindcss/vite';
        import react from '@vitejs/plugin-react';
        import noerd from '@noerd/react/vite';

        export default defineConfig({
            plugins: [
                laravel({
                    input: ['resources/css/app.css', 'resources/js/app.js', 'resources/css/noerd.css', 'resources/js/noerd/app.tsx'],
                    refresh: true,
                    fonts: [
                        bunny('Instrument Sans', {
                            weights: [400, 500, 600],
                        }),
                    ],
                }),
                tailwindcss(),
                react(),
                noerd(),
            ],
            server: {
                watch: {
                    ignored: ['**/storage/framework/views/**'],
                },
            },
        });

        JS)
        ->and(ViteConfig::buildsNoerd($patched))->toBeTrue();
});

it('reads a Vite config with characters beyond ASCII', function (): void {
    $config = "// Einstiegspunkte für die Übersicht\n" . zzLaravelViteConfig();

    expect(ViteConfig::patch($config))->toBe("// Einstiegspunkte für die Übersicht\n" . ViteConfig::patch(zzLaravelViteConfig()));
});

it('leaves a Vite config that builds noerd as it is', function (): void {
    $config = ViteConfig::patch(zzLaravelViteConfig());

    expect(ViteConfig::patch($config))->toBe($config);
});

it('keeps the options of a React plugin the host configured itself', function (): void {
    $config = "import { defineConfig } from \"vite\"\nimport laravel from \"laravel-vite-plugin\"\nimport react from \"@vitejs/plugin-react\"\n\nexport default defineConfig({ plugins: [laravel({ input: \"resources/js/app.ts\" }), react({ jsxRuntime: \"automatic\" })] })\n";

    expect(ViteConfig::patch($config))->toBe(
        "import { defineConfig } from \"vite\"\nimport laravel from \"laravel-vite-plugin\"\nimport react from \"@vitejs/plugin-react\"\nimport tailwindcss from \"@tailwindcss/vite\"\nimport noerd from \"@noerd/react/vite\"\n\n"
        . "export default defineConfig({ plugins: [laravel({ input: [\"resources/js/app.ts\", \"resources/css/noerd.css\", \"resources/js/noerd/app.tsx\"] }), react({ jsxRuntime: \"automatic\" }), tailwindcss(), noerd()] })\n",
    );
});

it('gives up on a Vite config it cannot read safely', function (string $config): void {
    expect(ViteConfig::patch($config))->toBeNull();
})->with([
    'no laravel plugin' => ["export default { plugins: [react()] }\n"],
    'input built elsewhere' => ["export default { plugins: [laravel({ input: entries })] }\n"],
    'plugins from a variable' => ["export default { plugins, build: { x: laravel({ input: ['a'] }) } }\n"],
]);

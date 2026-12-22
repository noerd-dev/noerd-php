<?php

declare(strict_types=1);

namespace Noerd\Helpers;

/**
 * Where noerd's frontend lives in the host and in a module, and the npm packages it needs.
 *
 * @internal
 */
final class HostFrontend
{
    public const PACKAGE = '@noerd/react';

    public const SCRIPT = 'resources/js/noerd/app.tsx';

    public const STYLE = 'resources/css/noerd.css';

    /** A page here replaces a package page of the same name. */
    public const PAGES = 'resources/js/noerd/pages';

    public const THEMES = 'resources/js/noerd/fields/themes';

    public const MODULE_FOLDER = 'resources/js';

    public const MODULE_SCRIPT = self::MODULE_FOLDER . '/noerd-module.ts';

    public const ENTRIES = [self::STYLE, self::SCRIPT];

    /**
     * `@noerd/react` must name the releases that match this version of the core.
     *
     * @var array<string, string>
     */
    public const NPM_PACKAGES = [
        self::PACKAGE => '^0.2.0',
        '@inertiajs/react' => '^3.11.0',
        'lucide-react' => '^1.88.0',
        'react' => '^19.3.0',
        'react-dom' => '^19.3.0',
        '@vitejs/plugin-react' => '^6.3.1',
        'laravel-vite-plugin' => '^3.1',
        'vite' => '^8.0.0',
        'tailwindcss' => '^4.0.0',
        '@tailwindcss/vite' => '^4.0.0',
        '@tailwindcss/forms' => '^0.5.11',
    ];

    /**
     * A host declaring a lower major version cannot build noerd's code.
     *
     * @var array<string, int>
     */
    public const REQUIRED_MAJORS = [
        'react' => 19,
        'react-dom' => 19,
        '@inertiajs/react' => 3,
        'tailwindcss' => 4,
        '@tailwindcss/vite' => 4,
        'lucide-react' => 1,
        'vite' => 8,
    ];
}

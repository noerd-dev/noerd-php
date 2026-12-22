<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | URL prefix of the noerd area (login, apps, profile, setup). Route names
    | are not affected.
    |
    */
    'routes' => [
        'prefix' => 'noerd',
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    |
    | password_login: off = sign-in only through another module (e.g. SSO).
    |                 The one switch a server may set (NOERD_PASSWORD_LOGIN):
    |                 SSO only in production, a password on a local machine.
    | username_login: on = sign-in by username, off = by e-mail address (then
    |                 the address is the username, so it may be switched on later).
    | impersonation:  off = no administrator signs in as another user.
    | account_deletion: off = nobody deletes their own account in the profile.
    |
    */
    'features' => [
        'password_login' => env('NOERD_PASSWORD_LOGIN', true),
        'username_login' => false,
        'impersonation' => true,
        'account_deletion' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenants
    |--------------------------------------------------------------------------
    |
    | Every installation works with tenants: noerd:install creates the first
    | one, and every record names its tenant from the first day on. While this
    | switch is off, that one tenant works in the background and no screen
    | speaks of tenants. Switched on, the screens show them and further
    | tenants may be created — in production too, no data has to change. A
    | database already holding several tenants shows them in any case.
    |
    */
    'tenants' => [
        'enabled' => env('NOERD_TENANTS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Resource API
    |--------------------------------------------------------------------------
    |
    | api:       off (NOERD_REST_ENABLED) = the REST API answers 404.
    | channels:  largest page and requests per minute per channel
    |            (null = no limit).
    |
    */
    'resources' => [
        'api' => [
            'enabled' => env('NOERD_REST_ENABLED', true),
            'prefix' => 'api/resources',
        ],
        'channels' => [
            'screen' => [
                'max_per_page' => 200,
                'rate_limit' => null,
            ],
            'api' => [
                'max_per_page' => 100,
                'rate_limit' => 120,
                'rate_limit_per_ip' => 3000,
            ],
            'mcp' => [
                'max_per_page' => 50,
                'rate_limit' => 60,
            ],
            'agent' => [
                'max_per_page' => 50,
                'rate_limit' => 120,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Temporary Files
    |--------------------------------------------------------------------------
    |
    | A private disk every server reaches, for the uploads and downloads between
    | two requests. Empty: they stay on the server that took them.
    |
    */
    'files' => [
        'temporary_disk' => env('NOERD_TEMPORARY_DISK'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Collections
    |--------------------------------------------------------------------------
    |
    | Folder of the setup collection schemas.
    |
    */
    'collections' => [
        'setup_yaml_path' => 'app-configs/setup/collections',
    ],

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | default:   the currency (ISO 4217) of a tenant that chose none in
    |            System Settings.
    | available: the currencies a tenant may choose, code => English name.
    |            Add any with two decimals; never remove one a tenant uses.
    |
    */
    'currency' => [
        'default' => 'EUR',
        'available' => [
            'EUR' => 'Euro',
            'USD' => 'US Dollar',
            'GBP' => 'British Pound',
            'CHF' => 'Swiss Franc',
            'CZK' => 'Czech Koruna',
            'DKK' => 'Danish Krone',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Display Formats
    |--------------------------------------------------------------------------
    |
    | Numbers and dates follow the locale of the reader (user, then tenant).
    | csv_delimiter: the column separator of every CSV export.
    |
    */
    'format' => [
        'csv_delimiter' => ';',
    ],

    /*
    |--------------------------------------------------------------------------
    | Appearance
    |--------------------------------------------------------------------------
    |
    | theme: the theme of every form — default, compact, numbered or a theme of
    | the project (noerd:make-theme); it holds for the whole installation.
    | logo, favicon, auth_background_image, auth_background_video: URLs or
    | paths, empty for none.
    | brand.active: default | white. An override wins over the preset.
    |
    */
    'appearance' => [
        'theme' => env('NOERD_THEME', 'default'),
        'logo' => '',
        'favicon' => '',
        'auth_background_image' => '',
        'auth_background_video' => '',

        'brand' => [
            'active' => 'default',

            'presets' => [
                'default' => [
                    'brand-bg' => '#f9f9f9',
                    'brand-navi' => '#fafafa',
                    'brand-navi-hover' => '#f5f5f5',
                    'brand-primary' => '#000',
                    'brand-primary-text' => '#fff',
                    'brand-secondary' => '#ffffff',
                    'brand-secondary-text' => '#374151',
                    'brand-danger' => '#fecaca',
                    'brand-danger-text' => '#374151',
                    'brand-border' => '#000',
                ],
                'white' => [
                    'brand-bg' => '#ffffff',
                    'brand-navi' => '#ffffff',
                    'brand-navi-hover' => '#f5f5f5',
                    'brand-primary' => '#000',
                    'brand-primary-text' => '#fff',
                    'brand-secondary' => '#ffffff',
                    'brand-secondary-text' => '#374151',
                    'brand-danger' => '#fecaca',
                    'brand-danger-text' => '#374151',
                    'brand-border' => '#000',
                ],
            ],

            'overrides' => [
                'brand-bg' => null,
                'brand-navi' => null,
                'brand-navi-hover' => null,
                'brand-primary' => null,
                'brand-primary-text' => null,
                'brand-secondary' => null,
                'brand-secondary-text' => null,
                'brand-danger' => null,
                'brand-danger-text' => null,
                'brand-border' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sidebar
    |--------------------------------------------------------------------------
    |
    | hide_app_bar: on = the apps column never shows.
    |
    */
    'sidebar' => [
        'hide_app_bar' => false,
        'apps_width' => '5rem',
        'navigation_width' => '17.5rem',
    ],

    /*
    |--------------------------------------------------------------------------
    | Generators
    |--------------------------------------------------------------------------
    |
    | search_modules: on = the noerd:make-* commands write into a module
    | below modules_path, off = into the project.
    |
    */
    'generators' => [
        'search_modules' => false,
        'modules_path' => 'app-modules',
    ],

    /*
    |--------------------------------------------------------------------------
    | Lists
    |--------------------------------------------------------------------------
    |
    | open_record.as: edit | show   (the form or the record to read)
    | open_record.in: modal | page  (above the list or as a page of its own)
    | `openRecord:` of a list YAML wins.
    |
    */
    'lists' => [
        'open_record' => [
            'as' => 'edit',
            'in' => 'modal',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Keyboard Shortcuts
    |--------------------------------------------------------------------------
    |
    | Format 'modifier+key'; modifiers: ctrl, shift, alt, meta.
    |
    */
    'keyboard_shortcuts' => [
        'search_focus' => 's',
        'new_entry' => 'n',
        'save' => 'ctrl+enter',
        'delete' => 'ctrl+backspace',
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Headers
    |--------------------------------------------------------------------------
    |
    | Sent with every page of the noerd area unless the response sets the
    | header itself; an empty value sends none.
    |
    */
    'security_headers' => [
        'X-Frame-Options' => 'SAMEORIGIN',
        'Content-Security-Policy' => "frame-ancestors 'self'",
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ],

    /*
    |--------------------------------------------------------------------------
    | Secret Names
    |--------------------------------------------------------------------------
    |
    | Columns and keys whose values never leave the server, on top of the
    | built-in names (password, token, api_key, …): extra adds names, except
    | treats a name as no secret.
    |
    */
    'secret_names' => [
        'extra' => [],
        'except' => [],
    ],
];

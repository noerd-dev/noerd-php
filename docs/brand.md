# Brand

The brand gives an installation its face: the colors, the logo and the picture of the sign-in page. You set all of it in the
`config/noerd.php` of your project. This makes the primary color blue:

```php
'appearance' => [
    'brand' => [
        'active' => 'default',

        'overrides' => [
            'brand-primary' => '#1d4ed8',
            'brand-primary-text' => '#ffffff',
        ],
    ],
],
```

The file already lists every key, so you only change values. Reload the page to see the result. The colors are not
compiled into the stylesheet, so you never rebuild the frontend for them.

The layout of the forms is a separate setting, the [theme](themes.md#theme-vs-brand).

## Colors

noerd brings two palettes, and `active` chooses one: `default` has a light gray background, `white` a white one. An unknown
name falls back to `default`.

Change single colors under `overrides`, as above. They apply on top of the active palette, and an empty value changes
nothing.

| Key | What it colors |
|---|---|
| `brand-bg` | The background of the page |
| `brand-navi` | The sidebar |
| `brand-navi-hover` | A navigation entry or a list row under the pointer |
| `brand-primary` | Primary buttons and accents |
| `brand-primary-text` | Text on the primary color |
| `brand-secondary` | Secondary buttons |
| `brand-secondary-text` | Text on the secondary color |
| `brand-danger` | Buttons that delete |
| `brand-danger-text` | Text on the danger color |
| `brand-border` | Emphasized borders and the focus ring |

### A Palette of Your Own

To replace all colors, add a palette under `presets` and make it the active one:

```php
'appearance' => [
    'brand' => [
        'active' => 'acme',

        'presets' => [
            'acme' => [
                'brand-bg' => '#f8fafc',
                'brand-navi' => '#eef2f7',
                'brand-navi-hover' => '#e2e8f0',
                'brand-primary' => '#1d4ed8',
                'brand-primary-text' => '#ffffff',
                'brand-secondary' => '#ffffff',
                'brand-secondary-text' => '#334155',
                'brand-danger' => '#fecaca',
                'brand-danger-text' => '#374151',
                'brand-border' => '#1d4ed8',
            ],
        ],
    ],
],
```

Name all ten colors. A missing one keeps the value of the default stylesheet.

### Using the Colors

In a page of your own, every color is available as a Tailwind class and as a CSS variable:

```tsx
<div className="bg-brand-primary text-brand-primary-text">…</div>
<div style={{ borderColor: 'var(--color-brand-border)' }}>…</div>
```

Do not repeat the colors in a Tailwind configuration. Tailwind would write fixed values into the stylesheet, and your
settings would no longer have an effect.

In PHP, for example for a mail or a PDF, ask the `BrandService`:

```php
use Noerd\Services\BrandService;

app(BrandService::class)->color('brand-primary'); // '#1d4ed8'
app(BrandService::class)->colors();               // all ten, by key
```

## Branding Assets

Put the files into the `public` folder and name their addresses:

```php
'appearance' => [
    'logo' => '/images/logo.svg',
    'favicon' => '/images/favicon.png',
    'auth_background_image' => '/images/sign-in.jpg',
    'auth_background_video' => '',
],
```

| Key | Where it appears |
|---|---|
| `logo` | On the sign-in page and the pages to reset a password |
| `favicon` | In the browser tab |
| `auth_background_image` | On the free half of the sign-in page, on large screens |
| `auth_background_video` | In place of the image, muted and in a loop |

All of them are empty by default. Set an image along with a video: it shows while the video loads, and for people who
prefer reduced motion. Use a short MP4 (H.264) or WebM file.

## Sidebar Dimensions

The sidebar consists of two columns: the app bar with the icons of the apps, and the navigation of the selected app.

```php
'sidebar' => [
    'hide_app_bar' => false,
    'apps_width' => '5rem',
    'navigation_width' => '17.5rem',
],
```

The widths take any CSS length. With `rem` the sidebar grows along with the font size of the browser.

A person can hide the app bar with the arrow at the bottom of the navigation. Set `hide_app_bar` to `true` to remove it for
everybody, for example when there is only one app. A home link at the bottom of the navigation then leads to the overview of
the apps.

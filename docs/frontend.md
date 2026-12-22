# Frontend

noerd draws its pages with React on [Inertia](https://inertiajs.com). The components come from the npm package
`@noerd/react`, and your project compiles them with its own Vite. You write React only when a page should look different
from the standard.

## The Files

`noerd:install` creates the frontend of noerd beside the one your application may already have:

| File | What it is |
|---|---|
| `resources/js/noerd/app.tsx` | The entry of the frontend |
| `resources/css/noerd.css` | The stylesheet |
| `resources/js/noerd/pages/` | Pages of your project |
| `resources/js/noerd/fields/themes/` | [Form themes](themes.md) of your project |
| `vite.config.ts` | Your Vite config, with the plugins of noerd added |

From then on the files are yours. An update does not overwrite them.

## Building

```bash
npm run dev      # while you work
npm run build    # for production
```

A change of a `.tsx` or `.css` file needs a build, a change of a YAML file does not.

## Changing a Page

Every page has a name, for example `sales/CustomersList`. noerd looks for the file in this order and takes the first one:

1. in your project: `resources/js/noerd/pages/sales/CustomersList.tsx`
2. in the module that ships the page
3. in `@noerd/react`, which draws every list, form, settings page and dashboard from its YAML

So you change a page of a module by creating a file of the same name in your project. What you can adjust in it is described
with [lists](list-view.md), [forms](detail-view.md) and [custom pages](custom-pages.md), and
[UI Parts](ui-parts.md) shows the buttons, menus and inputs you can use.

## The Entry File

```ts
import { createNoerdApp } from '@noerd/react/app'

void createNoerdApp({
    modules: import.meta.glob('../../../vendor/*/*/resources/js/noerd-module.ts', { eager: true }),
    pages: import.meta.glob('./pages/**/*.tsx'),
    themes: import.meta.glob('./fields/themes/**/*.tsx'),
})
```

`modules` collects what every installed module adds, whatever its vendor: pages, field types and entries of the top bar.

| Option | What it does |
|---|---|
| `modules`, `pages`, `themes` | The files that belong to the frontend |
| `requestTimeout` | After how many milliseconds a save or a step is given up, `30000` by default; `0` waits forever |

## The Stylesheet

```css
@import '@noerd/react/css/layers.css';
@import 'tailwindcss';
@import '@noerd/react/css/noerd.css';

@plugin '@tailwindcss/forms';

@source '../js/noerd';
@source '../../vendor/*/*/resources/js';
```

`layers.css` has to stay in the first line, so that your own styles win over those of the components. The `@source` lines
tell Tailwind where to look for classes. The colors are set in
`config/noerd.php`, see [Brand](brand.md).

If the stylesheet of your own application runs on Tailwind 4 as well, keep the files of noerd out of it:

```css
@source not "../js/noerd";
```

## The Vite Config

The installer adds what is missing to your Vite config and leaves the rest as it is. If it cannot read the file, it prints
the lines, and you add them yourself:

```ts
import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import noerd from '@noerd/react/vite'

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/noerd.css', 'resources/js/noerd/app.tsx'],
            refresh: true,
        }),
        react(),
        tailwindcss(),
        noerd(),
    ],
})
```

The build needs Vite 8, React 19, Inertia 3 and Tailwind CSS 4. If your project uses an older version of one of them, the
installer names it and stops before npm runs. Upgrade the package, then run `npm install && npm run build`.

## Icons and Fonts

Icons are [Lucide icons](https://lucide.dev/icons), named in YAML (`icon: handshake`). The build writes each one into a file
of its own, and the browser loads only the ones a page shows.

The font is Nunito Sans. It ships with noerd in `public/vendor/noerd/fonts`, so no page loads a font from another server. Set
another one at the end of `resources/css/noerd.css`:

```css
body {
    font-family: 'Inter', sans-serif;
}
```

@inject('brandService', 'Noerd\Services\BrandService')

<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">

<head>
    <meta charset="utf-8" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />

    <title inertia>{{ config('app.name', 'Noerd') }}</title>

    @if (config('noerd.appearance.favicon'))
        <link rel="icon" href="{{ config('noerd.appearance.favicon') }}" />
    @endif

    {{-- The weights every page uses load right away; a page with fonts of its own hands the view `preloadFonts` as false. --}}
    @if ($preloadFonts ?? true)
        @foreach (['Regular', 'Medium', 'SemiBold', 'Bold'] as $weight)
            <link rel="preload" href="{{ asset("vendor/noerd/fonts/NunitoSans-{$weight}.woff2") }}" as="font" type="font/woff2" crossorigin />
        @endforeach
    @endif
    {{-- Versioned by its content: after an update no browser keeps the old font list from its cache. --}}
    @php($fontsCss = public_path('vendor/noerd/fonts/fonts.css'))
    <link rel="stylesheet" href="{{ asset('vendor/noerd/fonts/fonts.css') }}{{ is_file($fontsCss) ? '?v=' . mb_substr((string) md5_file($fontsCss), 0, 12) : '' }}" />

    {{-- The first page's chunk loads together with the app, not after it. --}}
    @viteReactRefresh
    @vite(array_values(array_filter([...\Noerd\Helpers\HostFrontend::ENTRIES, \Noerd\Helpers\PageAsset::forPage($page['component'] ?? null, kind: $page['props'][\Noerd\Http\ScreenPage::KIND] ?? null)])))
    <link rel="stylesheet" href="{{ route('noerd.brand.css', ['v' => $brandService->stylesheetVersion()]) }}" />
    @inertiaHead
</head>

<body class="h-full bg-brand-bg">
    @inertia
</body>

</html>

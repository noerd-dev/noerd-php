{{--
    The fallback page of a refused app: self-contained (no asset pipeline, no
    stylesheet of a frontend package), so it renders the same in every
    installation. Inside the noerd area the Inertia page `noerd/Error` replaces
    it (NoerdServiceProvider::bootErrorPages()); this page remains for
    everything else, e.g. a frame.
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex" />
    <title>{{ __('Error') }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            background: #f3f4f6;
            color: #4b5563;
            font: 1rem/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }
        main {
            width: 100%;
            max-width: 28rem;
            padding: 2rem;
            text-align: center;
            background: #fff;
            border-radius: 0.5rem;
            box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);
        }
        svg { display: block; width: 4rem; height: 4rem; margin: 0 auto 1.5rem; color: #9ca3af; }
        svg.is-error { color: #ef4444; }
        h1 { margin: 0 0 1rem; font-size: 1.25rem; font-weight: 600; color: #111827; }
        p { margin: 0 0 0.25rem; }
        p:last-of-type { margin-bottom: 1.5rem; }
        a {
            display: inline-flex;
            align-items: center;
            padding: 0.5rem 1rem;
            border-radius: 0.375rem;
            background: #111827;
            color: #fff;
            text-decoration: none;
        }
        a:hover, a:focus-visible { background: #374151; }
    </style>
</head>
<body>
    <main>
        @if ($type === 'app_access_denied')
            {{-- Friendly denial, not an error: the person simply has no access to this app. --}}
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
            </svg>
            <h1>{{ __('No access') }}</h1>
            <p>{{ __('You do not have permission to view this area.') }}</p>
            <p>{{ __('Please contact your administrator to request access.') }}</p>
        @else
            <svg class="is-error" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
            </svg>
            <h1>{{ __('App not available') }}</h1>
            <p>{{ __('The app ":app" is not assigned to this tenant.', ['app' => $appName]) }}</p>
        @endif

        <a href="{{ url('/') }}">{{ __('Back to home') }}</a>
    </main>
</body>
</html>

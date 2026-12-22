<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers\Profile;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Noerd\Helpers\FormatHelper;
use Noerd\Helpers\Locales;
use Noerd\Helpers\NoerdAuth;
use Noerd\Models\NoerdLanguage;

/**
 * @internal
 */
final class ProfileLanguageController
{
    public function show(): Response
    {
        $user = NoerdAuth::user();

        return Inertia::render('noerd/profile/Language', [
            'language' => [
                'value' => (string) ($user->locale ?? 'en'),
                'options' => NoerdLanguage::active()
                    ->map(fn(NoerdLanguage $language): array => ['value' => (string) $language->code, 'label' => (string) $language->name])
                    ->values()
                    ->all(),
            ],
            'locale' => [
                // Unset follows the tenant; the picker shows what that resolves to.
                'value' => (string) ($user->format_locale ?? FormatHelper::locale()),
                'options' => collect(Locales::options())
                    ->map(fn(string $label, string $locale): array => ['value' => $locale, 'label' => $label])
                    ->values()
                    ->all(),
            ],
            'urls' => [
                'language' => route('noerd.profile.language.update', absolute: false),
                'locale' => route('noerd.profile.locale.update', absolute: false),
            ],
        ]);
    }

    public function updateLanguage(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in(NoerdLanguage::activeCodes())],
        ]);

        NoerdAuth::user()->setting->update($validated);

        // The redirect is answered in the language the person just chose.
        app()->setLocale($validated['locale']);
        Inertia::flash('message', __('Saved'));

        return back();
    }

    public function updateLocale(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'format_locale' => ['required', 'string', Rule::in(Locales::SUPPORTED)],
        ]);

        NoerdAuth::user()->setting->update($validated);

        Inertia::flash('message', __('Saved'));

        return back();
    }
}

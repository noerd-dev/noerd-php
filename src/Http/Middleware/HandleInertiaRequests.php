<?php

declare(strict_types=1);

namespace Noerd\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Middleware;
use Noerd\Helpers\AccessHelper;
use Noerd\Helpers\CurrencyHelper;
use Noerd\Helpers\KeyboardShortcutHelper;
use Noerd\Helpers\NoerdAuth;
use Noerd\Helpers\TenantHelper;
use Noerd\Helpers\ThemeHelper;
use Noerd\Http\Frame;
use Noerd\Presenters\ShellPresenter;

/**
 * Shares what every page needs; a frame shares only its errors.
 */
final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'noerd::app';

    /**
     * History is encrypted for a signed-in person, which needs HTTPS, so the back button shows nothing after a logout.
     */
    public function handle(Request $request, Closure $next)
    {
        if ($request->isSecure() && NoerdAuth::user() !== null) {
            Inertia::encryptHistory();
        }

        Frame::expectData($request);

        return Frame::answer($request, parent::handle($request, $next));
    }

    public function share(Request $request): array
    {
        if (Frame::active($request)) {
            return parent::share($request);
        }

        return [
            ...parent::share($request),
            'app' => fn(): array => $this->application(),
            'auth' => fn(): array => ['user' => $this->user()],
            'tenant' => fn(): ?array => $this->tenant(),
            'shell' => fn(): ?array => NoerdAuth::user() !== null ? app(ShellPresenter::class)->present($request) : null,
            // Sent once per language: signing in or out may change it.
            'translations' => Inertia::once(fn(): array => $this->translations())->as('translations.' . app()->getLocale()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function application(): array
    {
        return [
            'name' => config('app.name', 'noerd'),
            'locale' => app()->getLocale(),
            'branding' => $this->branding(),
            'shortcuts' => [
                'search_focus' => KeyboardShortcutHelper::parse('search_focus', 's'),
                'new_entry' => KeyboardShortcutHelper::parse('new_entry', 'n'),
                'save' => KeyboardShortcutHelper::parse('save', 'ctrl+enter'),
                'delete' => KeyboardShortcutHelper::parse('delete', 'ctrl+backspace'),
            ],
            'theme' => ThemeHelper::definition()->toFrontend(),
            'currency' => NoerdAuth::user() !== null && TenantHelper::currentTenantId() !== null ? CurrencyHelper::configForTenant() : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function user(): ?array
    {
        $user = NoerdAuth::user();

        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->getKey(),
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'initials' => (string) $user->initials(),
            'isAdmin' => AccessHelper::isAdmin($user),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    protected function tenant(): ?array
    {
        $tenant = NoerdAuth::user() !== null ? TenantHelper::getSelectedTenant() : null;

        return $tenant === null ? null : ['id' => (int) $tenant->id, 'name' => (string) $tenant->name];
    }

    /**
     * @return array<string, string|null>
     */
    protected function branding(): array
    {
        $video = config('noerd.appearance.auth_background_video') ?: null;
        $videoType = match (mb_strtolower(pathinfo((string) parse_url((string) $video, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'ogg', 'ogv' => 'video/ogg',
            'mov' => 'video/quicktime',
            default => null,
        };

        return [
            'logo' => config('noerd.appearance.logo') ?: null,
            'authBackgroundImage' => config('noerd.appearance.auth_background_image') ?: null,
            'authBackgroundVideo' => $video,
            'authBackgroundVideoType' => $video === null ? null : $videoType,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function translations(): array
    {
        $locale = app()->getLocale();
        $translations = [];
        $loader = app('translator')->getLoader();
        $paths = method_exists($loader, 'jsonPaths') ? $loader->jsonPaths() : [];
        $paths[] = lang_path();

        foreach ($paths as $path) {
            $file = mb_rtrim((string) $path, '/') . "/{$locale}.json";

            if (File::exists($file)) {
                $decoded = json_decode((string) File::get($file), true);

                if (is_array($decoded)) {
                    $translations = array_replace($translations, $decoded);
                }
            }
        }

        return $translations;
    }
}

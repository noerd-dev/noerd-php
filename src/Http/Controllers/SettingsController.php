<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use LogicException;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Http\FrameAnswer;
use Noerd\Http\ScreenPage;
use Noerd\Presenters\FormPresenter;
use Noerd\Resources\ResourceContext;
use Noerd\Settings\Settings;
use Noerd\Settings\SettingsFields;
use Noerd\Settings\SettingsGateway;
use Noerd\Settings\SettingsRegistry;

/**
 * The settings page of a settings class, read and written through the settings gateway.
 *
 * @internal
 */
final class SettingsController
{
    private readonly string $key;

    private readonly Screen $screen;

    private readonly Settings $settings;

    public function __construct(Request $request, SettingsRegistry $registry)
    {
        $screen = Screen::fromRoute($request->route());

        if ($screen?->kind !== ScreenKind::Settings || $screen->settings === null) {
            throw new LogicException('SettingsController serves only the settings pages of Route::noerd().');
        }

        $this->key = $screen->settings;
        $this->screen = $screen;
        $this->settings = $registry->get($this->key);
    }

    public function show(Request $request): Response
    {
        $gateway = app(SettingsGateway::class);
        $context = ResourceContext::screen();

        abort_unless($gateway->permits($this->key, $context, write: false), 403);

        return ScreenPage::render($this->screen, [
            'detail' => fn(): array => array_replace_recursive(app(FormPresenter::class)->present(
                str_replace('.', '-', (string) $request->route()?->getName()),
                $this->settings->layout(),
                $gateway->read($this->key, $context),
                route($request->route()?->getName() . '.update', absolute: false),
                canSave: $gateway->permits($this->key, $context, write: true),
            ), ['urls' => ['method' => 'put']]),
        ]);
    }

    public function update(Request $request): JsonResponse|RedirectResponse
    {
        app(SettingsGateway::class)->update($this->key, ResourceContext::screen(), SettingsFields::of($this->settings)->sent($request->input('record')));

        return FrameAnswer::make(__('Saved'))->respond($request);
    }
}

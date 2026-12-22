<?php

declare(strict_types=1);

namespace Noerd\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Noerd\CustomPages\CustomPage;
use Noerd\CustomPages\CustomPageGateway;
use Noerd\CustomPages\CustomPageTool;
use Noerd\CustomPages\PageResources;
use Noerd\Data\Screen;
use Noerd\Enums\ScreenKind;
use Noerd\Exceptions\CustomPageNotFoundException;
use Noerd\Helpers\ModalPosition;
use Noerd\Helpers\StaticConfigHelper;
use Noerd\Http\FrameAnswer;
use Noerd\Resources\Download;
use Noerd\Resources\ResourceContext;
use Noerd\Services\ScreenAccessService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the custom pages of `Route::noerd()` and the calls of their tools.
 *
 * @internal
 */
final class CustomPageController
{
    public function __construct(
        private readonly CustomPageGateway $customPageGateway,
        private readonly PageResources $pageResources,
        private readonly ScreenAccessService $screenAccessService,
    ) {}

    public function show(Request $request): Response
    {
        [$screen, $key] = $this->screen($request);
        $context = ResourceContext::screen();
        $modelId = $request->route('modelId');

        try {
            $opened = $this->customPageGateway->open($key, $context, $modelId, $request->query());
            $tools = $this->customPageGateway->tools($key, $context);
        } catch (CustomPageNotFoundException) {
            abort(404);
        }

        $arguments = array_filter(['modelId' => $modelId], fn(mixed $value): bool => $value !== null);

        return Inertia::render($screen->page, [
            ...$opened['props'],
            'custom' => [
                'modalPosition' => ModalPosition::of($this->config($opened['custom']->yaml())),
                'resources' => (object) $this->pageResources->of($opened['custom']->pageResources(), $context),
                'tools' => array_combine(
                    array_map(fn(CustomPageTool $tool): string => $tool->method->method, array_values($tools)),
                    array_map(fn(CustomPageTool $tool): array => [
                        'url' => route("{$screen->base}.tool", [...$arguments, 'tool' => $tool->name], false),
                        'readOnly' => $tool->readOnly,
                        'confirm' => $tool->confirm === null ? null : __($tool->confirm),
                        'destructive' => $tool->destructive,
                    ], array_values($tools)),
                ),
            ],
        ]);
    }

    /**
     * A read-only tool answers GET and POST, every other one POST only; a refusal is rendered as every refusal.
     */
    public function tool(Request $request): JsonResponse|BinaryFileResponse|RedirectResponse
    {
        [, $key] = $this->screen($request);
        $name = (string) $request->route('tool');
        $context = ResourceContext::screen();

        try {
            $tool = $this->customPageGateway->tools($key, $context)[$name] ?? null;

            if ($tool !== null && ! $tool->readOnly && ! $request->isMethod('POST')) {
                abort(405);
            }

            $answer = $this->customPageGateway->run($key, $name, $context, $request->route('modelId'), $request->isMethod('POST') ? $request->all() : $request->query());
        } catch (CustomPageNotFoundException) {
            abort(404);
        }

        $data = $answer->value;

        if ($data instanceof Download) {
            // A link of the page is a GET; a tool that writes answers the link to its file.
            if ($request->isMethodSafe()) {
                return $data->response();
            }

            $data = ['file' => $data->keep()];
        }

        $downloads = is_array($data) && isset($data['file']['url']) ? [(string) $data['file']['url']] : [];
        $frameAnswer = FrameAnswer::make($answer->message, $answer->url, downloads: $downloads);

        // A read-only call of a link answers data, whatever it accepts.
        return $request->isMethodSafe() ? $frameAnswer->withData($data)->response() : $frameAnswer->withData($data)->respond($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $component): array
    {
        $path = $this->screenAccessService->pathOf('custom', $component);

        return $path === null ? [] : StaticConfigHelper::parseYamlFile($path);
    }

    /**
     * @return array{Screen, string}
     */
    private function screen(Request $request): array
    {
        $screen = Screen::fromRoute($request->route());

        if ($screen?->kind !== ScreenKind::Custom || ! is_subclass_of((string) $screen->owner, CustomPage::class) || $screen->base === null) {
            throw new LogicException('CustomPageController serves only the custom pages of Route::noerd().');
        }

        return [$screen, $screen->owner::key()];
    }
}

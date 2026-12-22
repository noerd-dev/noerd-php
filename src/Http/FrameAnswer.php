<?php

declare(strict_types=1);

namespace Noerd\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use NoDiscard;

/**
 * What a write answers a frame or a JSON client, in the one form `{flash, redirect, close, data?}`; a full page gets it flashed.
 */
final readonly class FrameAnswer
{
    /**
     * @param  array<string, mixed>  $flash  `message`, `downloads` and what else was flashed
     * @param  string|null  $redirect  where the page goes on to; null stays and reads again
     * @param  bool  $close  whether the frame is done and closes
     */
    private function __construct(
        public array $flash,
        public ?string $redirect,
        public bool $close,
        public bool $hasData,
        public mixed $data,
    ) {}

    /**
     * @param  list<string>  $downloads  the links to the files the write made
     */
    public static function make(?string $message = null, ?string $redirect = null, bool $close = false, array $downloads = []): self
    {
        return new self(array_filter(['message' => $message, 'downloads' => $downloads === [] ? null : $downloads], fn(mixed $value): bool => $value !== null), $redirect, $close, false, null);
    }

    /**
     * @param  array<string, mixed>  $flash
     */
    public static function flashed(array $flash, ?string $redirect = null, bool $close = false): self
    {
        return new self($flash, $redirect, $close, false, null);
    }

    /**
     * Whether the request reads the answer as data: a frame, or a JSON client that is no Inertia visit.
     */
    public static function expected(Request $request): bool
    {
        return Frame::active($request) || ($request->expectsJson() && ! $request->header('X-Inertia'));
    }

    /**
     * The same answer carrying what the step or tool answered a machine client.
     */
    #[NoDiscard]
    public function withData(mixed $data): self
    {
        return clone($this, ['hasData' => true, 'data' => $data]);
    }

    /**
     * @return array{flash: array<string, mixed>|null, redirect: string|null, close: bool, data?: mixed}
     */
    public function body(): array
    {
        return [
            'flash' => $this->flash === [] ? null : $this->flash,
            'redirect' => $this->redirect,
            'close' => $this->close,
            ...($this->hasData ? ['data' => $this->data] : []),
        ];
    }

    public function response(): JsonResponse
    {
        return new JsonResponse($this->body());
    }

    /**
     * JSON for a frame or a JSON client; a full page gets the flash and goes on to the redirect, or back.
     */
    public function respond(Request $request): JsonResponse|RedirectResponse
    {
        if (self::expected($request)) {
            return $this->response();
        }

        if ($this->flash !== []) {
            Inertia::flash($this->flash);
        }

        return $this->redirect === null ? back() : redirect()->to($this->redirect);
    }
}

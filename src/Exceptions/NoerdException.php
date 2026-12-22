<?php

declare(strict_types=1);

namespace Noerd\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use Noerd\Enums\NoerdExceptionType;
use Symfony\Component\HttpFoundation\Response;

/**
 * An app the current user cannot work in, answered with a friendly 403 — an expected refusal, never
 * reported to the log.
 */
class NoerdException extends Exception implements ShouldntReport
{
    public function __construct(
        public NoerdExceptionType $type,
        public ?string $appName = null,
    ) {
        parent::__construct(match ($type) {
            NoerdExceptionType::AppNotAssigned => "App '{$appName}' is not assigned to this tenant",
            NoerdExceptionType::AppAccessDenied => "App '{$appName}' is not accessible for this user",
        });
    }

    public function render(?Request $request = null): Response
    {
        if (($request ?? request())->expectsJson()) {
            return response()->json(['message' => $this->getMessage(), 'type' => $this->type->value], 403);
        }

        return response()->view('noerd::errors.standalone', $this->viewData(), 403);
    }

    /**
     * @return array{type: string, appName: string|null}
     */
    public function viewData(): array
    {
        return ['type' => $this->type->value, 'appName' => $this->appName];
    }
}

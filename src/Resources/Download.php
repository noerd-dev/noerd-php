<?php

declare(strict_types=1);

namespace Noerd\Resources;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use NoDiscard;
use Noerd\Services\TemporaryDownloadService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Mime\MimeTypes;

/**
 * A file a tool, a lookup or a step answers with: sent at once, or kept for a link that works for an hour.
 */
final readonly class Download
{
    /** The types a browser shows without running anything of the file: every other type is saved, even when asked inline. */
    public const INLINE_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain', 'video/mp4', 'audio/mpeg'];

    private function __construct(
        public string $path,
        public string $name,
        public string $mime,
        private bool $temporary,
        private bool $inline = false,
    ) {}

    public static function of(string $name, string $contents, ?string $mime = null): self
    {
        return self::write($name, fn(string $path) => File::put($path, $contents), $mime);
    }

    /**
     * @param  Closure(string): mixed  $write  writes the file to the path it is handed
     */
    public static function write(string $name, Closure $write, ?string $mime = null): self
    {
        $path = app(TemporaryDownloadService::class)->path();
        $write($path);

        return new self($path, $name, $mime ?? self::mimeOf($name), temporary: true);
    }

    /**
     * @param  bool  $temporary  whether the file goes once it was sent
     */
    public static function file(string $path, string $name, ?string $mime = null, bool $temporary = false): self
    {
        return new self($path, $name, $mime ?? self::mimeOf($name), $temporary);
    }

    /**
     * Shown in the browser instead of saved, e.g. a PDF — only for a type of `INLINE_TYPES`.
     */
    #[NoDiscard]
    public function inline(): self
    {
        return clone($this, ['inline' => true]);
    }

    public function response(): BinaryFileResponse
    {
        $name = str_replace(['/', '\\', '%'], '-', $this->name);
        $fallback = (string) preg_replace('/[^\x20-\x7e]/', '', Str::ascii($name));

        return (new BinaryFileResponse($this->path, headers: [
            'Content-Type' => $this->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], public: false))
            ->setContentDisposition($this->isInline() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $name, $fallback === '' ? 'file' : $fallback)
            ->deleteFileAfterSend($this->temporary);
    }

    /**
     * Kept for a client that cannot take the file in the answer itself.
     *
     * @return array{name: string, mime: string, size: int, url: string, expires_at: string}
     */
    public function keep(): array
    {
        return app(TemporaryDownloadService::class)->keep($this);
    }

    /**
     * The text of a small text file, which a machine client reads without the link.
     */
    public function text(int $maxBytes = 100_000): ?string
    {
        $isText = str_starts_with($this->mime, 'text/') || in_array($this->mime, ['application/json', 'application/xml'], true);

        if (! $isText || File::size($this->path) > $maxBytes) {
            return null;
        }

        $contents = File::get($this->path);

        return mb_check_encoding($contents, 'UTF-8') ? $contents : null;
    }

    public function isInline(): bool
    {
        return $this->inline && in_array(mb_strtolower(mb_trim(explode(';', $this->mime)[0])), self::INLINE_TYPES, true);
    }

    public function isTemporary(): bool
    {
        return $this->temporary;
    }

    private static function mimeOf(string $name): string
    {
        return MimeTypes::getDefault()->getMimeTypes(mb_strtolower(pathinfo($name, PATHINFO_EXTENSION)))[0] ?? 'application/octet-stream';
    }
}

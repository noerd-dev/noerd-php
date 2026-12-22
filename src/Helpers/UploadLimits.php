<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Http\UploadedFile;

/**
 * The upload limits of the PHP configuration; the dropzone splits a larger selection into several requests.
 *
 * @internal
 */
final class UploadLimits
{
    /** Never kept, whatever the field says: a server or a desktop would run them. */
    private const REFUSED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'asp', 'aspx', 'jsp', 'htaccess', 'exe', 'com', 'bat', 'cmd', 'msi', 'dll', 'scr', 'vbs', 'ps1', 'jar',
    ];

    /** A browser runs the script in them. */
    private const SCRIPT_EXTENSIONS = ['html', 'htm', 'xhtml', 'xht', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt'];

    /** Shown as text whatever they hold, and often holding markup. */
    private const TEXT_EXTENSIONS = ['txt', 'md', 'markdown', 'csv', 'tsv', 'log', 'json', 'yml', 'yaml', 'eml', 'ics', 'css', 'js'];

    /**
     * Whether HTML, SVG or XML hides behind the name of another type, e.g. `invoice.pdf`.
     */
    public static function isDisguisedScript(UploadedFile $file): bool
    {
        return self::holdsScript($file)
            && ! in_array(mb_strtolower($file->getClientOriginalExtension()), [...self::SCRIPT_EXTENSIONS, ...self::TEXT_EXTENSIONS], true);
    }

    /**
     * Whether the content alone is HTML, SVG or XML.
     */
    public static function holdsScript(UploadedFile $file): bool
    {
        return in_array(mb_strtolower((string) $file->guessExtension()), self::SCRIPT_EXTENSIONS, true);
    }

    public static function isRefused(UploadedFile $file): bool
    {
        return array_intersect(
            [mb_strtolower($file->getClientOriginalExtension()), mb_strtolower((string) $file->guessExtension())],
            self::REFUSED_EXTENSIONS,
        ) !== [];
    }

    public static function maxFilesPerRequest(): int
    {
        $limit = (int) ini_get('max_file_uploads');

        return $limit > 0 ? $limit : 20;
    }

    /**
     * Bytes per request with a margin for the multipart body; `0` means no limit.
     */
    public static function maxBytesPerRequest(): int
    {
        $postMax = self::bytes((string) ini_get('post_max_size'));

        if ($postMax <= 0) {
            return 0;
        }

        return max(1, $postMax - (int) max(524288, $postMax * 0.05));
    }

    /**
     * Bytes of the largest single file; `0` means no limit.
     */
    public static function maxFileBytes(): int
    {
        $limits = array_filter(
            [self::bytes((string) ini_get('upload_max_filesize')), self::maxBytesPerRequest()],
            fn(int $bytes): bool => $bytes > 0,
        );

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * Parse a PHP shorthand size (`200M`) into bytes; `0` and `-1` mean no limit.
     */
    public static function bytes(string $value): int
    {
        $value = mb_trim($value);

        if ($value === '') {
            return 0;
        }

        $number = (float) $value;

        if ($number <= 0) {
            return 0;
        }

        return match (mb_strtolower(mb_substr($value, -1))) {
            'g' => (int) ($number * 1024 * 1024 * 1024),
            'm' => (int) ($number * 1024 * 1024),
            'k' => (int) ($number * 1024),
            default => (int) $number,
        };
    }
}

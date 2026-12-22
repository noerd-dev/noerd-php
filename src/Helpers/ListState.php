<?php

declare(strict_types=1);

namespace Noerd\Helpers;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Support\Header;

/**
 * The sorting, filters and view a person last chose for a list, kept in the session until they sign out.
 */
final class ListState
{
    /** Sent when the person changed the list; a poll or a reload never counts as a choice. */
    public const CHANGED_HEADER = 'X-Noerd-List-Changed';

    public const SESSION_KEY = 'noerd.list_state';

    private const KEPT = ['sort', 'direction', 'per_page', 'view', 'cf', 'filter'];

    /** Whatever of these an address names wins over the kept state. */
    private const ADDRESSED = [...self::KEPT, 'search', 'page', 'select'];

    private const LISTS = 100;

    /**
     * Keep what the person changed, or answer the kept state for an address that names none.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function follow(Request $request, string $list, array $query): array
    {
        $tenantId = TenantHelper::currentTenantId();
        $userId = NoerdAuth::id();

        if ($tenantId === null || $userId === null || ! $request->hasSession()) {
            return [];
        }

        $person = self::SESSION_KEY . ".{$tenantId}.{$userId}";
        $key = md5(serialize([$list, Arr::whereNotNull(Arr::except($query, self::ADDRESSED))]));
        $lists = (array) $request->session()->get($person, []);

        if ($request->hasHeader(self::CHANGED_HEADER)) {
            unset($lists[$key]);
            $state = self::of($query, self::KEPT);

            if ($state !== []) {
                $lists[$key] = $state;
            }

            $request->session()->put($person, array_slice($lists, -self::LISTS, preserve_keys: true));

            return [];
        }

        return $request->hasHeader(Header::PARTIAL_COMPONENT) || Arr::hasAny($query, self::ADDRESSED) ? [] : (array) ($lists[$key] ?? []);
    }

    /**
     * The named parts of a list address: text only, one level deep.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function of(array $query, array $keys): array
    {
        $state = [];

        foreach (Arr::only($query, $keys) as $key => $value) {
            if (is_array($value)) {
                $value = array_map(fn(mixed $entry): string => is_scalar($entry) ? mb_substr((string) $entry, 0, 255) : '', array_slice($value, 0, 50, true));
                ksort($value);
            } elseif (is_scalar($value)) {
                $value = mb_substr((string) $value, 0, 255);
            }

            if ($value !== null && $value !== '' && $value !== []) {
                $state[$key] = $value;
            }
        }

        ksort($state);

        return $state;
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}

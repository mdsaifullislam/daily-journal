<?php

namespace App\Support;

use Closure;

/**
 * Shared bounds for client-controlled list/search/journal input (issue #6).
 */
class RequestInput
{
    public const MAX_PER_PAGE = 100;

    public const MAX_CONTENT_LENGTH = 200000;

    public const MAX_DATA_BYTES = 200000;

    public const MAX_TAGS = 50;

    /**
     * Clamp a client-supplied per_page to a sane positive range.
     * Non-numeric input falls back to the endpoint default.
     */
    public static function perPage(mixed $value, int $default): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max(1, min(self::MAX_PER_PAGE, (int) $value));
    }

    /**
     * Build a LIKE "contains" pattern with %, _ and the escape character
     * itself escaped. Callers must pair this with `ESCAPE '!'` in the
     * query: SQLite (the default connection) has no default LIKE escape
     * character, and '!' avoids the backslash string-literal differences
     * between SQLite, MySQL and PostgreSQL.
     */
    public static function likeContains(string $search): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    }

    /**
     * Validation rule bounding the JSON-encoded size of an array payload,
     * so nested strings cannot bypass the content length limit.
     */
    public static function boundedJsonSize(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null) {
                return;
            }

            $encoded = json_encode($value);

            if ($encoded === false || strlen($encoded) > self::MAX_DATA_BYTES) {
                $fail('The :attribute payload is too large.');
            }
        };
    }
}

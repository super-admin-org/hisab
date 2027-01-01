<?php

namespace OpenHisab\Support;

/**
 * Canonical JSON for hashing: keys sorted at every level, no whitespace, UTF-8 and slashes unescaped.
 * Every port must produce the same bytes for the same data.
 */
final class Canonical
{
    public static function json(mixed $value): string
    {
        return json_encode(self::sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function hash(?string $previous, mixed $payload): string
    {
        return hash('sha256', ($previous ?? '').self::json($payload));
    }

    private static function sort(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => self::sort($v), $value);
    }
}

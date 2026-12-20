<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Casts a PostgreSQL integer[] column to and from a sorted, deduplicated PHP int array.
 *
 * @implements CastsAttributes<list<int>, array<int, int|string>|string|null>
 */
class PgIntArray implements CastsAttributes
{
    /**
     * @return list<int>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        return self::parse($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return self::format($value);
    }

    /**
     * @return list<int>
     */
    public static function parse(mixed $value): array
    {
        if (is_array($value)) {
            $ints = array_values(array_unique(array_map('intval', $value)));
            sort($ints);

            return $ints;
        }

        if (! is_string($value)) {
            return [];
        }

        $trimmed = trim($value, " \t\n\r\0\x0B{}");
        if ($trimmed === '') {
            return [];
        }

        $ints = array_values(array_unique(array_map('intval', explode(',', $trimmed))));
        sort($ints);

        return $ints;
    }

    /**
     * @param  array<int, int|string>|string|null  $value
     */
    public static function format(mixed $value): string
    {
        $ints = self::parse($value);

        return '{' . implode(',', $ints) . '}';
    }
}

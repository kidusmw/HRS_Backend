<?php

namespace App\Support;

final class MinorUnits
{
    /**
     * V1 monetary columns are decimal(10, 2). Reject excess precision.
     */
    public static function parse(mixed $amount): ?int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }

        if (! preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts)) {
            return null;
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }
}

<?php

namespace App\Support;

use Closure;

final class RecoveryResponseTiming
{
    /**
     * Apply a bounded minimum duration to accepted recovery requests.
     * Slow database or mail operations can still exceed the minimum.
     * Do not hold a database transaction during the padding.
     */
    public static function run(Closure $operation): mixed
    {
        $floor = max(100000, min(1000000, (int) config('app.recovery_response_floor_us', 250000)));
        $start = hrtime(true);

        try {
            return $operation();
        } finally {
            $remaining = ($floor * 1000) - (hrtime(true) - $start);
            if ($remaining > 0) {
                usleep((int) ceil($remaining / 1000));
            }
        }
    }
}

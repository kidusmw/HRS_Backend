<?php

namespace Database\Seeders;

use RuntimeException;

final class DemoSeederGuard
{
    public static function ensureAllowed(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo seeding is restricted to local and testing environments.');
        }
    }
}

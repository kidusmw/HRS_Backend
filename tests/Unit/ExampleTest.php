<?php

use App\Enums\UserRole;

it('preserves the persisted role identifiers', function () {
    expect(array_column(UserRole::cases(), 'value'))->toEqualCanonicalizing([
        'superadmin', 'admin', 'manager', 'receptionist', 'client',
    ]);
});

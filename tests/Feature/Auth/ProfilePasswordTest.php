<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('changes a password only after verifying the current password', function () {
    $user = User::factory()->create(['password' => 'old-password']);
    $this->actingAs($user, 'sanctum')->putJson('/api/profile/password', [
        'currentPassword' => 'old-password', 'newPassword' => 'new-password', 'confirmPassword' => 'new-password',
    ])->assertOk();
    expect(Hash::check('new-password', $user->fresh()->password))->toBeTrue()
        ->and(Hash::check('old-password', $user->fresh()->password))->toBeFalse();
});

it('leaves the password unchanged when verification or confirmation fails', function (string $current, string $confirmation) {
    $user = User::factory()->create(['password' => 'old-password']);
    $hash = $user->password;
    $this->actingAs($user, 'sanctum')->putJson('/api/profile/password', [
        'currentPassword' => $current, 'newPassword' => 'new-password', 'confirmPassword' => $confirmation,
    ])->assertUnprocessable();
    expect($user->fresh()->password)->toBe($hash);
})->with([['wrong-password', 'new-password'], ['old-password', 'different-password']]);

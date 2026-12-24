<?php

use App\Services\Chapa\ChapaClient;

it('rejects unsigned or incorrectly signed webhooks before contacting the gateway', function (array $headers) {
    config(['services.chapa.webhook_secret' => 'test-only-secret']);
    $this->mock(ChapaClient::class, function ($mock) {
        $mock->shouldNotReceive('verifyPayment');
    });

    $this->postJson('/api/webhooks/chapa', ['tx_ref' => 'test-reference'], $headers)
        ->assertUnauthorized()->assertJsonPath('message', 'Invalid webhook signature');
})->with([
    'unsigned' => [[]],
    'incorrect signature' => [['Chapa-Signature' => 'invalid']],
]);

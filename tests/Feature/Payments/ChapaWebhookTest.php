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

it('CP07 S06 preserves raw body signature acceptance through both distinct header names', function (string $header) {
    config(['services.chapa.webhook_secret' => 'test-only-secret']);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('verifyPayment'));
    $body = '{"tx_ref":"cp07-no-local-payment"}';
    $this->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        $header => hash_hmac('sha256', $body, 'test-only-secret'),
    ], $body)->assertOk()->assertJsonPath('message', 'Webhook received');
})->with(['HTTP_CHAPA_SIGNATURE', 'HTTP_X_CHAPA_SIGNATURE']);

it('CP07 S06 retains any-valid-header behavior without accepting a modified body', function (bool $validBody) {
    config(['services.chapa.webhook_secret' => 'test-only-secret']);
    $this->mock(ChapaClient::class, fn ($mock) => $mock->shouldNotReceive('verifyPayment'));
    $body = '{"tx_ref":"cp07-no-local-payment"}';
    $signature = hash_hmac('sha256', $body, 'test-only-secret');
    $response = $this->call('POST', '/api/webhooks/chapa', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CHAPA_SIGNATURE' => 'invalid',
        'HTTP_X_CHAPA_SIGNATURE' => $signature,
    ], $validBody ? $body : '{"tx_ref":"modified-reference"}');
    $response->assertStatus($validBody ? 200 : 401);
})->with([true, false]);

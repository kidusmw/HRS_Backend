<?php

use App\DTO\Payments\Chapa\InitiateChapaPaymentRequestDto;
use App\Exceptions\Payments\ChapaRequestFailedException;
use App\Exceptions\Payments\ChapaVerificationFailedException;
use App\Services\Chapa\ChapaClient;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.chapa.base_url' => 'https://gateway.example.test/v1', 'services.chapa.secret_key' => 'fake-secret']);
    Http::preventStrayRequests();
});

it('sends the expected checkout payload and parses a valid response', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response(['data' => ['checkout_url' => 'https://checkout.example.test/pay', 'status' => 'pending']])]);
    $dto = new InitiateChapaPaymentRequestDto('test-ref', 125.5, 'ETB', '+251911000050', 'customer@example.test', 'Test', 'Customer', 'https://app.example.test/webhook', 'https://app.example.test/return');
    $response = app(ChapaClient::class)->initiatePayment($dto);
    expect($response->txRef)->toBe('test-ref')->and($response->checkoutUrl)->toBe('https://checkout.example.test/pay');
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['tx_ref'] === 'test-ref' && (float) $request['amount'] === 125.5
        && $request['currency'] === 'ETB' && $request['callback_url'] === 'https://app.example.test/webhook');
    Http::assertSentCount(1);
});

it('rejects a successful HTTP response missing a checkout URL', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/initialize' => Http::response(['data' => []])]);
    $dto = new InitiateChapaPaymentRequestDto('test-ref', 100, 'ETB', null, 'customer@example.test', 'Test', 'Customer', 'https://app.example.test/webhook', 'https://app.example.test/return');
    expect(fn () => app(ChapaClient::class)->initiatePayment($dto))->toThrow(ChapaRequestFailedException::class);
});

it('raises a domain error for an unsuccessful verification response', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/test-ref' => Http::response(['message' => 'Unavailable'], 503)]);
    expect(fn () => app(ChapaClient::class)->verifyPayment('test-ref'))->toThrow(ChapaVerificationFailedException::class);
    Http::assertSentCount(1);
});

it('wraps a gateway connection failure in a domain error', function () {
    Http::fake(['https://gateway.example.test/v1/transaction/verify/test-ref' => Http::failedConnection()]);
    expect(fn () => app(ChapaClient::class)->verifyPayment('test-ref'))->toThrow(ChapaVerificationFailedException::class);
});

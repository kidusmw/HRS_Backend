<?php

use Illuminate\Support\Facades\Http;

it('rejects absent or nonstring public verification references without provider traffic', function (string $query) {
    Http::preventStrayRequests();
    Http::fake();
    $this->getJson('/api/payments/chapa/verify'.$query)->assertUnprocessable()->assertJsonValidationErrors(['tx_ref']);
    Http::assertNothingSent();
})->with(['', '?tx_ref%5B%5D=invalid']);

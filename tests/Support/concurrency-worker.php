<?php

// Test-only subprocess: never invoked by production code.
use App\Actions\Payments\Chapa\HandleChapaWebhookAction;
use App\Actions\Payments\Chapa\InitiatePaymentForIntentAction;
use App\Actions\Payments\Chapa\RefundChapaPaymentAction;
use App\DTO\Payments\Chapa\CreatePaymentForIntentDto;
use App\DTO\Payments\Chapa\RefundChapaPaymentRequestDto;
use App\Models\Payment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('HRS_CONCURRENCY_TESTS') !== '1' || ! $app->environment('testing')
    || config('database.default') !== 'mysql'
    || config('database.connections.mysql.database') !== 'hrs_ci'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.url')) {
    throw new RuntimeException('Refusing to run outside isolated MySQL CI.');
}

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$dir = $input['dir'];
$id = $input['worker'];
$peer = $id === 'a' ? 'b' : 'a';

function awaitMarker(string $path, float $seconds): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        clearstatcache(true, $path);
        if (is_file($path)) {
            return true;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    return false;
}

// A bounded race rendezvous, not a mandatory two-party lock: a serialized
// implementation can legitimately stop its second worker from reaching here.
$raceDiagnostic = ['reached' => false, 'peer_reached_in_window' => null];
$atRacePoint = function () use ($dir, $id, $peer, &$raceDiagnostic): void {
    if (is_file("$dir/$id.race")) {
        return;
    }
    touch("$dir/$id.race");
    $raceDiagnostic['reached'] = true;
    $raceDiagnostic['peer_reached_in_window'] = awaitMarker("$dir/$peer.race", 3.0);
};

config([
    'services.chapa.base_url' => 'https://gateway.example.test/v1',
    'services.chapa.secret_key' => 'fake-concurrency-key',
    'services.chapa.webhook_secret' => 'fake-concurrency-secret',
]);
Http::preventStrayRequests();
Http::fake([
    'https://gateway.example.test/v1/transaction/initialize' => function () use ($dir, $id, $input, $atRacePoint) {
        file_put_contents("$dir/$id.initialize", "initialize\n", FILE_APPEND | LOCK_EX);
        file_put_contents("$dir/$id.init-level", (string) DB::transactionLevel());
        if ($input['init_crash'] ?? false) {
            // Deliberately terminate the isolated test worker at the I/O boundary.
            // A local finally/catch block must not be necessary for durable correlation.
            exit(73);
        }
        if ($input['barrier'] === 'initialize') {
            $atRacePoint();
        }

        return Http::response(['data' => [
            'checkout_url' => 'https://checkout.example.test/'.$input['ref'],
            'status' => 'pending',
        ]]);
    },
    'https://gateway.example.test/v1/transaction/verify/*' => function () use ($dir, $id, $input, $atRacePoint) {
        file_put_contents("$dir/$id.verify", "verify\n", FILE_APPEND | LOCK_EX);
        if ($input['barrier'] === 'verify') {
            $atRacePoint();
        }
        if ($input['provider_unavailable'] ?? false) {
            return Http::response(['message' => 'Synthetic provider outage'], 503);
        }

        return Http::response(['data' => ['tx_ref' => $input['ref'], 'status' => 'success', 'amount' => $input['verify_amount'] ?? 200, 'currency' => 'ETB']]);
    },
    'https://gateway.example.test/v1/refund/provider-duplicate-refund' => function () use ($dir, $id, $input, $atRacePoint) {
        file_put_contents("$dir/$id.refund-level", (string) DB::transactionLevel());
        file_put_contents("$dir/$id.refund", "refund\n", FILE_APPEND | LOCK_EX);
        if (($input['refund_crash'] ?? null) === 'post') {
            exit(74);
        }
        if ($input['wait_for_webhook'] ?? false) {
            if (! awaitMarker("$dir/b.webhook-done", 10.0)) {
                throw new RuntimeException('Webhook peer did not complete during refund POST');
            }
        } elseif ($input['barrier'] === 'refund') {
            $atRacePoint();
        }

        return Http::response(['status' => 'success', 'data' => ['ref_id' => 'duplicate-refund-id']]);
    },
    'https://gateway.example.test/v1/refund/duplicate-refund-id/verify' => function () use ($input, $dir, $id) {
        file_put_contents("$dir/$id.refund-verify-level", (string) DB::transactionLevel());
        file_put_contents("$dir/$id.refund-verify", "verify\n", FILE_APPEND | LOCK_EX);
        if (($input['refund_crash'] ?? null) === 'verify') {
            exit(75);
        }
        $claim = Payment::findOrFail($input['payment'])->meta['refund_claim'];

        return Http::response(['status' => 'success', 'data' => ['ref_id' => 'duplicate-refund-id',
            'payment_reference' => 'provider-duplicate-refund', 'merchant_reference' => $claim['merchant_reference'],
            'amount' => '200.00', 'currency' => 'ETB', 'status' => 'refunded']]);
    },
]);

if ($input['barrier'] === 'overlap') {
    DB::listen(function ($query) use ($atRacePoint) {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'select exists') && str_contains($sql, 'reservations')
            && str_contains($sql, 'room_id') && str_contains($sql, 'check_in')
            && str_contains($sql, 'check_out')) {
            $atRacePoint();
        }
    });
}

// Record distinct physical sessions before releasing either request.
$connection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
touch("$dir/$id.ready");
if ($input['barrier'] !== 'serial' && ! awaitMarker("$dir/$peer.ready", 12.0)) {
    throw new RuntimeException('Peer failed to reach start barrier.');
}

$result = ['connection' => $connection, 'kind' => $input['kind']];
try {
    if ($input['kind'] === 'walkin') {
        $request = Request::create('/api/receptionist/reservations', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
        ], json_encode($input['payload'], JSON_THROW_ON_ERROR));
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $result['status'] = $response->getStatusCode();
        $result['response_message'] = json_decode($response->getContent(), true)['message'] ?? null;
        $kernel->terminate($request, $response);
    } elseif ($input['kind'] === 'webhook-http' || $input['kind'] === 'verify-http') {
        if (($input['wait_for_refund'] ?? false) && ! awaitMarker("$dir/a.refund", 10.0)) {
            throw new RuntimeException('Refund peer did not reach committed provider POST');
        }
        $body = json_encode(['tx_ref' => $input['ref']], JSON_THROW_ON_ERROR);
        $request = $input['kind'] === 'webhook-http'
            ? Request::create('/api/webhooks/chapa', 'POST', [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_CHAPA_SIGNATURE' => hash_hmac('sha256', $body, 'fake-concurrency-secret'),
            ], $body)
            : Request::create('/api/payments/chapa/verify?'.http_build_query(['tx_ref' => $input['ref']]), 'GET', [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
            ]);
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $result['status'] = $response->getStatusCode();
        $result['transaction_level'] = DB::transactionLevel();
        $kernel->terminate($request, $response);
        if (($input['wait_for_refund'] ?? false) || ($input['signal_fulfillment'] ?? false)) {
            touch("$dir/$id.webhook-done");
        }
    } elseif ($input['kind'] === 'webhook') {
        $event = ['tx_ref' => $input['ref']];
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $app->make(HandleChapaWebhookAction::class)->execute($event, [hash_hmac('sha256', $body, 'fake-concurrency-secret')], $body);
        $result['status'] = 200;
    } elseif ($input['kind'] === 'initialize') {
        $dto = new CreatePaymentForIntentDto(
            $input['intent'], $input['ref'], 200, 'ETB',
            'https://app.example.test/webhook',
            'https://app.example.test/return?tx_ref='.$input['ref'],
        );
        $response = $app->make(InitiatePaymentForIntentAction::class)->execute($dto);
        $result['status'] = 200;
        $result['checkout_url'] = $response->checkoutUrl;
        $result['tx_ref'] = $response->txRef;
        $result['transaction_level'] = DB::transactionLevel();
    } elseif ($input['kind'] === 'refund') {
        if (($input['wait_for_fulfillment'] ?? false) && ! awaitMarker("$dir/a.webhook-done", 10.0)) {
            throw new RuntimeException('Fulfillment peer did not commit before refund');
        }
        $app->make(RefundChapaPaymentAction::class)->execute(new RefundChapaPaymentRequestDto($input['payment'], 'Concurrent test', $input['actor']));
        $result['status'] = 200;
        $result['transaction_level'] = DB::transactionLevel();
    } else {
        throw new RuntimeException('Unknown worker kind.');
    }
} catch (Throwable $e) {
    $result['error'] = $e::class;
    $result['message'] = $e->getMessage();
}
$result['race_point'] = $raceDiagnostic;
echo json_encode($result, JSON_THROW_ON_ERROR);

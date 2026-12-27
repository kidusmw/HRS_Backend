<?php

// Test-only subprocess. No external notification delivery or real credentials.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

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
Notification::fake();
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$dir = $input['dir'];
$id = $input['worker'];
$result = [
    'connection' => (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
    'paused' => false, 'peer_started' => false, 'peer_finished_during_pause' => false,
];
function ir01WorkerWait(string $path, float $seconds): bool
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
if ($id === 'a') {
    DB::listen(function ($query) use ($input, $dir, &$result) {
        if ($result['paused']) {
            return;
        }
        $sql = strtolower($query->sql);
        $table = ($input['pause'] === 'recovery-read') ? 'password_reset_tokens' : 'users';
        if (! str_starts_with(ltrim($sql), 'select') || ! str_contains($sql, $table)
            || ! in_array($input['email'], $query->bindings, true)) {
            return;
        }
        $result['paused'] = true;
        touch($dir.'/a.read');
        $result['peer_started'] = ir01WorkerWait($dir.'/b.started', 12);
        if (! $result['peer_started']) {
            throw new RuntimeException('Peer did not start.');
        }
        // Old code lets the peer complete while the first worker holds a stale
        // read. Correct serialization may block it; the pause is bounded.
        $result['peer_finished_during_pause'] = ir01WorkerWait($dir.'/b.finished', 5);
    });
}

[$uri, $payload, $bearer] = match ($input['kind']) {
    'recover' => ['/api/password/reset', [
        'email' => $input['email'], 'token' => $input['token'],
        'password' => $input['password'], 'password_confirmation' => $input['password'],
    ], null],
    'login' => ['/api/login', ['email' => $input['email'], 'password' => $input['password']], null],
    'admin-reset' => ['/api/super_admin/users/'.$input['target_id'].'/reset-password', [], $input['actor_token']],
};
$headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
if ($bearer !== null) {
    $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
}
touch("$dir/$id.started");
try {
    $request = Request::create($uri, 'POST', [], [], [], $headers, json_encode($payload, JSON_THROW_ON_ERROR));
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    $result['status'] = $response->getStatusCode();
    $body = json_decode($response->getContent(), true);
    $result['issued_token_id'] = isset($body['access_token']) ? (int) explode('|', $body['access_token'], 2)[0] : null;
    $kernel->terminate($request, $response);
} finally {
    touch("$dir/$id.finished");
}
echo json_encode($result, JSON_THROW_ON_ERROR);

<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->actor = User::factory()->create(['role' => UserRole::SUPERADMIN]);
    $this->withToken($this->actor->createToken('reporting')->plainTextToken);
});

it('S04 lists accurate hotel room counts without one room count query per hotel', function () {
    $expected = [];
    foreach ([0, 1, 3, 2] as $count) {
        $hotel = Hotel::factory()->create();
        Room::factory()->count($count)->create(['hotel_id' => $hotel->id]);
        $expected[$hotel->id] = $count;
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $response = $this->getJson('/api/super_admin/hotels?per_page=15')->assertOk();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $actual = collect($response->json('data'))->pluck('roomsCount', 'id')->all();
    ksort($actual);
    ksort($expected);
    expect($actual)->toBe($expected);
    $standaloneCounts = count(array_filter($queries, fn ($entry) => preg_match('/^select\s+count\(\*\)\s+as\s+aggregate\s+from\s+"rooms"/i', $entry['query']) === 1));
    fwrite(STDOUT, 'CP06_S04_QUERY_EVIDENCE '.json_encode(['standalone_room_counts' => $standaloneCounts], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($standaloneCounts)->toBe(0);
    Http::assertNothingSent();
});

it('S04 retains accurate room counts for a single hotel response', function () {
    $hotel = Hotel::factory()->create();
    Room::factory()->count(2)->create(['hotel_id' => $hotel->id]);
    $this->getJson("/api/super_admin/hotels/{$hotel->id}")
        ->assertOk()->assertJsonPath('data.roomsCount', 2);
    Http::assertNothingSent();
});

it('S07 rejects unbounded or invalid superadmin user page sizes', function (string $size) {
    $this->getJson('/api/super_admin/users?per_page='.$size)
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
    Http::assertNothingSent();
})->with(['0', '101', '10001', '-1', 'abc']);

it('S07 retains paginated user filtering and metadata at the supported maximum', function () {
    $hotel = Hotel::factory()->create();
    $users = User::factory()->count(3)->create(['hotel_id' => $hotel->id, 'role' => UserRole::CLIENT]);
    User::factory()->create(['role' => UserRole::CLIENT]);
    $response = $this->getJson("/api/super_admin/users?hotelId={$hotel->id}&role=client&per_page=100")
        ->assertOk()->assertJsonPath('meta.per_page', 100)->assertJsonPath('meta.total', 3)
        ->assertJsonCount(3, 'data');
    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe($users->pluck('id')->sort()->values()->all());
    Http::assertNothingSent();
});

it('S07 preserves stable nonoverlapping user pages for unchanged data', function () {
    $hotel = Hotel::factory()->create();
    $users = User::factory()->count(3)->create(['hotel_id' => $hotel->id, 'role' => UserRole::CLIENT]);
    $endpoint = "/api/super_admin/users?hotelId={$hotel->id}&per_page=2";
    $first = $this->getJson($endpoint.'&page=1')->assertOk()
        ->assertJsonPath('meta.total', 3)->assertJsonCount(2, 'data');
    $second = $this->getJson($endpoint.'&page=2')->assertOk()
        ->assertJsonPath('meta.total', 3)->assertJsonCount(1, 'data');
    expect(array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')))
        ->toBe($users->pluck('id')->all());
    Http::assertNothingSent();
});

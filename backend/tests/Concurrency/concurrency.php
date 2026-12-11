<?php

/**
 * Uji konkurensi dan beban terhadap MySQL sungguhan lewat HTTP (bukan di dalam satu proses uji).
 *
 * Menyalakan peladen bawaan PHP dengan beberapa pekerja, lalu menembakkan permintaan sinkron bersamaan lewat curl_multi:
 *   A. unggahan ganda (satu penjualan yang sama dikirim banyak kali sekaligus)
 *   B. dua perangkat menjual barang terakhir bersamaan
 *   C. tutup shift ganda (id operasi sama, dan id operasi berbeda)
 *   D. pembayaran utang ganda (client_id sama)
 *   E. beban: ratusan penjualan lewat banyak koneksi, lalu pemeriksaan buku besar dan stok
 *
 * MENGHAPUS SELURUH ISI basis data (migrate:fresh). Karena itu menolak jalan kecuali CONCURRENCY_ALLOW_WIPE=yes dan
 * nama basis datanya berakhiran _test atau _concurrency.
 *
 *   cd backend
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=tokoin_concurrency DB_USERNAME=... DB_PASSWORD=... \
 *   CONCURRENCY_ALLOW_WIPE=yes php tests/Concurrency/concurrency.php [--sales=200] [--workers=8]
 *
 * Kode keluar 0 bila semua pemeriksaan lulus, 1 bila ada yang gagal, 2 bila prasyarat tidak terpenuhi.
 */

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Item;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StockFlag;
use App\Models\Unit;
use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$opts = getopt('', ['sales::', 'workers::']);
$salesCount = (int) ($opts['sales'] ?? 200);
$workers = (int) ($opts['workers'] ?? 8);

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.mysql.database');
if (config('database.default') !== 'mysql' || getenv('CONCURRENCY_ALLOW_WIPE') !== 'yes' || ! preg_match('/_(test|concurrency)$/', $database)) {
    fwrite(STDERR, "Menolak jalan: butuh DB_CONNECTION=mysql, CONCURRENCY_ALLOW_WIPE=yes, dan nama basis data berakhiran _test atau _concurrency (sekarang: '{$database}').\n");
    exit(2);
}

$failures = [];
$check = function (bool $ok, string $what) use (&$failures) {
    echo ($ok ? '  ok     ' : '  GAGAL  ').$what."\n";
    if (! $ok) {
        $failures[] = $what;
    }
};

Artisan::call('migrate:fresh', ['--force' => true]);

// ---------- peladen ----------
$port = 18000 + random_int(0, 999);
$base = "http://127.0.0.1:{$port}";
$env = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => (string) $workers, 'APP_ENV' => 'local', 'APP_DEBUG' => 'false']);
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__.'/../../public'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__.'/../..', $env);
register_shutdown_function(function () use ($server) {
    if (is_resource($server)) {
        proc_terminate($server);
    }
});
for ($i = 0; $i < 50; $i++) {
    $c = @file_get_contents("{$base}/up");
    if ($c !== false) {
        break;
    }
    usleep(200_000);
}
if (@file_get_contents("{$base}/up") === false) {
    fwrite(STDERR, "Peladen uji tidak naik di {$base}.\n");
    exit(2);
}
echo "Peladen uji di {$base} dengan {$workers} pekerja; basis data {$database}\n";

// ---------- alat HTTP ----------
/** @param list<array{method?: string, path: string, body?: array, token?: string, key?: string}> $reqs @return list<array{status: int, json: ?array, ms: float}> */
function fire(string $base, array $reqs): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($reqs as $i => $r) {
        $ch = curl_init($base.$r['path']);
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if (isset($r['token'])) {
            $headers[] = 'Authorization: Bearer '.$r['token'];
        }
        if (isset($r['key'])) {
            $headers[] = 'X-Device-Key: '.$r['key'];
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $r['method'] ?? 'POST', CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120,
            CURLOPT_POSTFIELDS => isset($r['body']) ? json_encode($r['body']) : null]);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 0.05);
        }
    } while ($running && $status === CURLM_OK);

    $out = [];
    foreach ($handles as $i => $ch) {
        $body = (string) curl_multi_getcontent($ch);
        $out[$i] = ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($body, true), 'ms' => curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000, 'raw' => $body];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);

    return $out;
}

function one(string $base, array $req): array
{
    return fire($base, [$req])[0];
}

// ---------- data awal ----------
$pcs = Unit::create(['name' => 'pcs']);
$mie = Item::create(['code' => 'M', 'name' => 'Mie', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
$last = Item::create(['code' => 'L', 'name' => 'Barang Terakhir', 'base_unit_id' => $pcs->id, 'price' => 10000, 'cost' => 8000]);
StockLedger::post($mie->id, 1_000_000, 'adjustment', 'seed:mie', now()->subYear());
StockLedger::post($last->id, 1, 'adjustment', 'seed:last', now()->subYear());

$sessions = [];
foreach (['A1', 'B1'] as $code) {
    [$device, $key] = Device::register("HP {$code}", $code);
    $user = User::factory()->role(Role::Cashier)->create(['username' => "kasir-{$code}", 'pin' => '123456']);
    $login = one($base, ['path' => '/api/login', 'body' => ['username' => $user->username, 'pin' => '123456'], 'key' => $key]);
    if ($login['status'] !== 200) {
        fwrite(STDERR, "Login {$code} gagal: {$login['raw']}\n");
        exit(2);
    }
    $sessions[$code] = ['user' => $user, 'device' => $device, 'token' => $login['json']['token'], 'shift' => "shift-{$code}"];
}
$owner = User::factory()->role(Role::Owner)->create(['username' => 'pemilik', 'pin' => '123456']);
[, $ownerKey] = Device::register('HP Owner', 'O1');
$ownerLogin = one($base, ['path' => '/api/login', 'body' => ['username' => 'pemilik', 'pin' => '123456'], 'key' => $ownerKey]);
$ownerToken = $ownerLogin['json']['token'] ?? null;

$sync = fn (string $code, array $ops) => ['path' => '/api/sync', 'body' => ['operations' => $ops], 'token' => $sessions[$code]['token']];
foreach ($sessions as $code => $s) {
    $r = one($base, $sync($code, [['id' => $s['shift'], 'type' => 'shift_open', 'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 100000, 'cashier_id' => $s['user']->id, 'device_code' => $code]]]));
    if (($r['json']['results'][0]['status'] ?? null) !== 'acknowledged') {
        fwrite(STDERR, "Buka shift {$code} gagal: {$r['raw']}\n");
        exit(2);
    }
}

$sale = function (string $code, int $seq, Item $item, int $qty = 1) use ($sessions) {
    $s = $sessions[$code];
    $total = $item->price * $qty;

    return [
        'shift_id' => $s['shift'], 'receipt_no' => sprintf('TKN-%s-20261209-%04d', $code, $seq), 'created_at' => '2026-12-09T03:00:00.000Z',
        'cashier_id' => $s['user']->id, 'device_code' => $code, 'customer_group_id' => null,
        'subtotal' => $total, 'line_discounts' => 0, 'cart_discount' => 0, 'promo_discount' => 0, 'rounding' => 0, 'total' => $total, 'promos' => [],
        'lines' => [['itemId' => $item->id, 'name' => $item->name, 'unitId' => $item->base_unit_id, 'qty' => $qty, 'baseQty' => $qty, 'unitPrice' => $item->price,
            'listPrice' => $item->price, 'subtotal' => $total, 'discount' => 0, 'promoDiscount' => 0, 'total' => $total]],
        'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total, 'change' => 0]],
    ];
};
$statuses = fn (array $responses) => array_map(fn ($r) => $r['json']['results'][0]['status'] ?? "http{$r['status']}", $responses);

// ---------- A. unggahan ganda ----------
echo "\nA. unggahan ganda: satu penjualan dikirim 12 kali bersamaan\n";
$payload = $sale('A1', 1, $mie, 2);
$res = fire($base, array_fill(0, 12, $sync('A1', [['id' => 'dup-1', 'type' => 'sale', 'payload' => $payload]])));
$st = array_count_values($statuses($res));
$check(($st['acknowledged'] ?? 0) === 1, 'tepat satu unggahan diterima (acknowledged): '.json_encode($st));
$check(($st['duplicate'] ?? 0) === 11, 'sebelas lainnya duplicate');
$check(Sale::where('client_id', 'dup-1')->count() === 1, 'satu baris penjualan di basis data');
$check(DB::table('sale_lines')->count() === 1, 'satu baris barang');
$check(DB::table('stock_movements')->where('type', 'sale')->where('item_id', $mie->id)->count() === 1, 'stok berkurang sekali (satu mutasi)');
$check((int) $mie->fresh()->stock_qty === 1_000_000 - 2, 'saldo stok mie turun tepat 2');

// ---------- B. barang terakhir dijual dua perangkat ----------
echo "\nB. dua perangkat menjual barang terakhir bersamaan\n";
$res = fire($base, [
    $sync('A1', [['id' => 'last-a', 'type' => 'sale', 'payload' => $sale('A1', 2, $last)]]),
    $sync('B1', [['id' => 'last-b', 'type' => 'sale', 'payload' => $sale('B1', 1, $last)]]),
]);
$check($statuses($res) === ['acknowledged', 'acknowledged'], 'kedua penjualan diterima (barang sudah keluar di toko): '.json_encode($statuses($res)));
$check((int) $last->fresh()->stock_qty === -1, 'stok menjadi -1, bukan 0 atau -2: '.$last->fresh()->stock_qty);
$check(StockFlag::where('item_id', $last->id)->count() === 1, 'tepat satu bendera stok negatif');
$check(StockFlag::where('open_item_id', $last->id)->count() === 1, 'bendera itu terbuka');
$check(array_filter(array_map(fn ($r) => $r['json']['results'][0]['negative_stock'] ?? null, $res)) !== [], 'perangkat diberi tahu stok negatif');

// ---------- C. tutup shift ganda ----------
echo "\nC. tutup shift ganda\n";
$closePayload = fn (string $code, int $counted) => ['shift_id' => $sessions[$code]['shift'], 'closed_at' => '2026-12-09T10:00:00.000Z', 'counted_cash' => $counted,
    'sales_count' => 99, 'movements_count' => 0, 'returns_count' => 0, 'voids_count' => 0, 'cashier_id' => $sessions[$code]['user']->id];
$res = fire($base, array_map(fn ($n) => $sync('A1', [['id' => 'close-same', 'type' => 'shift_close', 'payload' => $closePayload('A1', 111111)]]), range(1, 8)));
$st = array_count_values($statuses($res));
$check(($st['acknowledged'] ?? 0) === 1, 'id operasi sama: tepat satu acknowledged, sisanya duplicate/ditolak: '.json_encode($st));
$check(Shift::where('client_id', 'shift-A1')->whereNotNull('closed_at')->count() === 1, 'shift A1 tertutup sekali');

$res = fire($base, array_map(fn ($n) => $sync('B1', [['id' => "close-b-{$n}", 'type' => 'shift_close', 'payload' => $closePayload('B1', 200000 + $n)]]), range(1, 8)));
$st = array_count_values($statuses($res));
$check(($st['acknowledged'] ?? 0) === 1, 'id operasi berbeda untuk shift yang sama: tepat satu acknowledged: '.json_encode($st));
$shiftB = Shift::where('client_id', 'shift-B1')->first();
$winner = array_search('acknowledged', $statuses($res), true);
$check($shiftB->counted_cash === 200000 + ($winner + 1), "hitungan kas pemenang tidak ditimpa penutupan lain (kas={$shiftB->counted_cash}, pemenang=close-b-".($winner + 1).')');

echo "\nC2. buka shift ganda untuk kasir yang sama (id operasi berbeda)\n";
[, $keyC] = Device::register('HP C1', 'C1');
$userC = User::factory()->role(Role::Cashier)->create(['username' => 'kasir-C', 'pin' => '123456']);
$tokenC = one($base, ['path' => '/api/login', 'body' => ['username' => 'kasir-C', 'pin' => '123456'], 'key' => $keyC])['json']['token'];
$res = fire($base, array_map(fn ($n) => ['path' => '/api/sync', 'token' => $tokenC, 'body' => ['operations' => [['id' => "open-c-{$n}", 'type' => 'shift_open',
    'payload' => ['opened_at' => '2026-12-09T02:00:00.000Z', 'opening_float' => 0, 'cashier_id' => $userC->id, 'device_code' => 'C1']]]]], range(1, 8)));
$st = array_count_values($statuses($res));
$check(($st['acknowledged'] ?? 0) === 1, 'tepat satu shift berhasil dibuka: '.json_encode($st));
$check(Shift::where('user_id', $userC->id)->whereNull('closed_at')->count() === 1, 'hanya satu shift terbuka untuk kasir itu di basis data');

// ---------- D. pembayaran utang ganda ----------
echo "\nD. pembayaran utang ganda\n";
$customer = Customer::create(['name' => 'Bu Sari']);
$customer->forceFill(['credit_limit' => 1_000_000])->save();
$opening = one($base, ['path' => "/api/customers/{$customer->id}/opening-balance", 'body' => ['amount' => 100000], 'token' => $ownerToken]);
$check($opening['status'] === 201, 'saldo awal pelanggan dicatat (HTTP '.$opening['status'].')');
$res = fire($base, array_map(fn () => ['path' => "/api/customers/{$customer->id}/payments", 'body' => ['client_id' => 'pay-1', 'amount' => 40000, 'method' => 'qris'], 'token' => $sessions['A1']['token']], range(1, 10)));
$codes = array_count_values(array_map(fn ($r) => $r['status'], $res));
$check((int) $customer->fresh()->balance === 60000, 'utang turun sekali saja: saldo '.(int) $customer->fresh()->balance.' (harus 60000); kode HTTP '.json_encode($codes));

// ---------- E. beban ----------
echo "\nE. beban: {$salesCount} penjualan bersamaan lewat {$workers} pekerja\n";
// buka shift baru (shift lama sudah terkunci)
foreach ($sessions as $code => &$s) {
    $s['shift'] = "shift-{$code}-2";
    one($base, $sync($code, [['id' => $s['shift'], 'type' => 'shift_open', 'payload' => ['opened_at' => '2026-12-09T02:30:00.000Z', 'opening_float' => 0, 'cashier_id' => $s['user']->id, 'device_code' => $code]]]));
}
unset($s);
$t0 = microtime(true);
$reqs = [];
for ($n = 0; $n < $salesCount; $n++) {
    $code = $n % 2 === 0 ? 'A1' : 'B1';
    $reqs[] = $sync($code, [['id' => "load-{$n}", 'type' => 'sale', 'payload' => $sale($code, 1000 + $n, $mie)]]);
}
$res = [];
foreach (array_chunk($reqs, $workers * 2) as $batch) {
    array_push($res, ...fire($base, $batch));
}
$elapsed = microtime(true) - $t0;
$st = array_count_values($statuses($res));
$lat = array_column($res, 'ms');
sort($lat);
$p = fn (float $q) => round($lat[(int) min(count($lat) - 1, floor($q * count($lat)))]);
$check(($st['acknowledged'] ?? 0) === $salesCount, "semua {$salesCount} penjualan diterima: ".json_encode($st));
$check(Sale::where('client_id', 'like', 'load-%')->count() === $salesCount, 'jumlah baris penjualan sama dengan yang dikirim');
printf("  ukur   %d penjualan dalam %.1f dtk = %.1f/dtk; latensi p50 %d ms, p95 %d ms, maks %d ms\n", $salesCount, $elapsed, $salesCount / $elapsed, $p(0.5), $p(0.95), max($lat));

// ---------- konsistensi akhir ----------
echo "\nKonsistensi akhir\n";
$check(Artisan::call('tokoin:stock-check') === 0, 'tokoin:stock-check lulus (saldo stok = jumlah mutasi)');
$check(Artisan::call('tokoin:ledger-check') === 0, 'tokoin:ledger-check lulus (buku besar seimbang)');
$check((int) $mie->fresh()->stock_qty === 1_000_000 - 2 - $salesCount, 'stok mie = awal - 2 - '.$salesCount.': '.(int) $mie->fresh()->stock_qty);

echo "\n".($failures ? count($failures).' pemeriksaan GAGAL.' : 'Semua pemeriksaan lulus.')."\n";
exit($failures ? 1 : 0);

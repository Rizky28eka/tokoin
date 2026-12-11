<?php
// Data uji untuk tes peramban. Hanya untuk basis data SQLite sementara yang namanya berakhiran e2e.sqlite.
$backend = dirname(__DIR__, 2).'/backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Device;
use App\Models\Item;
use App\Models\Unit;
use App\Models\User;
use App\Support\StockLedger;
use Illuminate\Support\Facades\Artisan;

if (! str_ends_with((string) config('database.connections.sqlite.database'), 'e2e.sqlite') || config('database.default') !== 'sqlite') {
    fwrite(STDERR, "Menolak: hanya untuk basis data e2e.sqlite.\n");
    exit(2);
}
[, $out, $pin] = $argv;
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('cache:clear');
User::factory()->role(App\Enums\Role::Owner)->create(['username' => 'pemilik', 'name' => 'Pemilik Uji', 'pin' => $pin]);
[, $key] = Device::register('HP Uji', 'U1');
$pcs = Unit::create(['name' => 'pcs']);
$items = [['Mie Goreng Indomie', 3500, '8998866200318', true], ['Teh Botol Sosro', 5000, '8996001600269', true], ['Minyak Goreng 2 L', 38000, null, false],
    ['Sabun Mandi Batang Wangi Melati Ukuran Keluarga Isi Empat', 12500, null, false]];
foreach ($items as $i => [$name, $price, $barcode, $fav]) {
    $item = Item::create(['code' => 'K'.$i, 'name' => $name, 'base_unit_id' => $pcs->id, 'price' => $price, 'cost' => (int) ($price * 0.8), 'is_favorite' => $fav]);
    if ($barcode) {
        $item->barcodes()->create(['barcode' => $barcode]);
    }
    StockLedger::post($item->id, 50, 'adjustment', 'seed:'.$item->id, now()->subDay());
}
file_put_contents($out, json_encode(['deviceKey' => $key, 'pin' => $pin]));

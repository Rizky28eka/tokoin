<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stok = jumlah semua mutasi. items.stock_qty hanyalah salinan cepat yang HANYA boleh diubah oleh StockLedger
        // dalam transaksi yang sama dengan penulisan mutasi; `php artisan tokoin:stock-check` memeriksa keduanya selalu sama.
        Schema::table('items', function (Blueprint $table) {
            $table->bigInteger('stock_qty')->default(0)->after('cost');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->bigInteger('quantity'); // satuan DASAR, bertanda: + masuk, - keluar
            $table->string('type', 24)->index();
            $table->string('ref', 64); // asal mutasi, mis. sale_line:12; (type, ref) unik agar sinkron ulang tidak menggandakan
            $table->string('reason', 200)->nullable();
            $table->timestamp('occurred_at')->index(); // waktu KEJADIAN, bukan waktu tiba di server
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('device_id')->nullable()->constrained('devices');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['type', 'ref']);
            $table->index(['item_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('stock_qty');
        });
    }
};

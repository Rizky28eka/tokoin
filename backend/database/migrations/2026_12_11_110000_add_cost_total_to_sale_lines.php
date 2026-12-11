<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Harga pokok baris pada saat penjualan diterima server (biaya rata-rata barang × jumlah satuan dasar). Kosong untuk penjualan lama:
        // margin hanya dihitung dari baris yang punya biaya, dan laporan menandai bila ada baris tanpa biaya.
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('cost_total')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_lines', fn (Blueprint $t) => $t->dropColumn('cost_total'));
    }
};

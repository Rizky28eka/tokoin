<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tanda stok negatif: dibuka otomatis saat stok barang turun di bawah 0, ditutup otomatis saat stok kembali >= 0
        // lewat buku besar (penerimaan, koreksi, void, opname). Tidak ada tombol "tutup" supaya tidak bisa disembunyikan.
        Schema::create('stock_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->string('status', 10)->default('open')->index(); // open | resolved
            // sama dengan item_id selama terbuka, NULL setelah ditutup: indeks unik memastikan satu tanda terbuka per barang
            $table->unsignedBigInteger('open_item_id')->nullable()->unique();
            $table->bigInteger('lowest_qty'); // stok terendah selama tanda terbuka
            $table->string('cause_type', 24); // jenis mutasi yang pertama kali membuat stok negatif
            $table->string('cause_ref', 64);
            $table->timestamp('cause_occurred_at'); // kapan kejadiannya (penjualan offline: waktu di kasir, bukan waktu tiba)
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_type', 24)->nullable();
            $table->string('resolved_ref', 64)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_flags');
    }
};

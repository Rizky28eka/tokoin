<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('tracks_expiry')->default(false)->after('is_active');
        });

        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->string('batch_no', 40)->default(''); // kosong = tanpa nomor; (barang, nomor, tanggal) unik
            $table->date('expiry_date'); // hari TERAKHIR barang boleh dijual
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['item_id', 'batch_no', 'expiry_date']);
            $table->index('expiry_date');
        });

        // Sisa batch = jumlah alokasi. Hanya ditambah, seperti buku besar stok. Stok barang tetap dipegang StockLedger;
        // alokasi hanya menjawab "yang ada ini dari batch mana". Selisihnya (stok tanpa batch) sah dan terlihat.
        Schema::create('batch_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('batches');
            $table->bigInteger('quantity'); // satuan dasar, bertanda
            $table->string('type', 24);
            $table->string('ref', 64);
            $table->string('origin_ref', 64)->nullable(); // untuk pengembalian: baris penjualan asal (sale_line:N)
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['type', 'ref', 'batch_id']);
            $table->index('origin_ref');
        });

        Schema::table('purchase_lines', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->constrained('batches');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('batch_id');
        });
        Schema::dropIfExists('batch_allocations');
        Schema::dropIfExists('batches');
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('tracks_expiry');
        });
    }
};

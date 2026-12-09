<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pesanan dari katalog publik. Harga dan total dihitung SERVER saat pesanan dibuat dan disalin ke baris (tidak berubah bila harga barang berubah).
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique(); // dibacakan pelanggan di WhatsApp, mis. PSN-261209-K7QD
            $table->string('client_id', 48)->unique(); // kunci idempotensi dari halaman pelanggan
            $table->string('status', 12)->default('new')->index(); // new | confirmed | ready | done | cancelled | expired (alur di 5.3)
            $table->string('customer_name', 100);
            $table->string('customer_phone', 16); // 62...
            $table->string('note', 200)->nullable();
            $table->unsignedBigInteger('total');
            $table->timestamp('consented_at'); // persetujuan memakai nama dan nomor untuk memproses pesanan
            $table->timestamps();
            $table->index(['customer_phone', 'created_at']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders');
            $table->foreignId('item_id')->constrained('items');
            $table->string('name', 255); // nama saat dipesan
            $table->string('unit_name', 40);
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('base_qty'); // satuan dasar, dipakai reservasi stok (5.3)
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};

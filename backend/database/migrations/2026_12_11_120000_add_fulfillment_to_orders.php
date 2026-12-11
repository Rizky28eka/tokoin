<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->unsignedBigInteger('fee');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Cara pengambilan dicatat pada pesanan. Nama zona dan ongkos disalin: mengubah zona kemudian tidak mengubah pesanan yang sudah dibuat.
        Schema::table('orders', function (Blueprint $table) {
            $table->string('fulfillment', 8)->default('pickup');
            $table->date('pickup_date')->nullable();
            $table->string('pickup_slot', 11)->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->string('delivery_zone_name', 60)->nullable();
            $table->unsignedBigInteger('delivery_fee')->default(0);
            $table->string('address', 200)->nullable();
            $table->unsignedBigInteger('sale_id')->nullable()->index(); // penjualan yang menutup pesanan ini (tanpa FK: orders dibuat sebelum sales di urutan migrasi lain)
        });

        // Ongkos antar ikut total penjualan; order_id menghubungkan penjualan dengan pesanan yang ditutupnya.
        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_fee')->default(0);
            $table->unsignedBigInteger('order_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['delivery_fee', 'order_id']));
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('delivery_zone_id');
            $t->dropColumn(['fulfillment', 'pickup_date', 'pickup_slot', 'delivery_zone_name', 'delivery_fee', 'address', 'sale_id']);
        });
        Schema::dropIfExists('delivery_zones');
    }
};

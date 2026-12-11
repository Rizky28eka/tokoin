<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Satu tabel datar untuk keempat jenis promo; kolom yang tak dipakai jenisnya dibiarkan kosong (divalidasi di PromoController).
        Schema::create('promos', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('type', 16);
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->boolean('stackable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->json('days')->nullable();
            $table->string('time_from', 5)->nullable();
            $table->string('time_to', 5)->nullable();
            $table->unsignedInteger('buy_qty')->nullable();
            $table->unsignedInteger('free_qty')->nullable();
            $table->unsignedInteger('bundle_qty')->nullable();
            $table->unsignedBigInteger('bundle_price')->nullable();
            $table->unsignedBigInteger('price')->nullable();
            $table->unsignedBigInteger('min_amount')->nullable();
            $table->string('discount_type', 8)->nullable();
            $table->unsignedBigInteger('discount_value')->nullable();
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->timestamps();
        });

        // Potongan promo tercatat terpisah dari diskon manual: tidak masuk batas diskon kasir.
        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedBigInteger('promo_discount')->default(0);
        });
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('promo_discount')->default(0);
        });

        // Salinan nama dan potongan per promo pada saat penjualan; promo boleh diubah atau dihapus kemudian.
        Schema::create('sale_promos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promo_id')->nullable()->constrained('promos')->nullOnDelete();
            $table->string('name', 100);
            $table->unsignedBigInteger('amount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_promos');
        Schema::table('sale_lines', fn (Blueprint $t) => $t->dropColumn('promo_discount'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('promo_discount'));
        Schema::dropIfExists('promos');
    }
};

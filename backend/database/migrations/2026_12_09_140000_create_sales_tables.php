<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Semua uang bilangan bulat rupiah. client_id = kunci idempotensi dari perangkat.
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('receipt_no', 40)->unique();
            $table->foreignId('device_id')->constrained('devices');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('customer_group_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('sold_at')->index();
            $table->timestamp('received_at');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('line_discounts');
            $table->unsignedBigInteger('cart_discount');
            $table->bigInteger('rounding');
            $table->unsignedBigInteger('total');
            $table->string('status', 16)->default('completed');
            $table->json('flags')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items');
            $table->string('name');
            $table->foreignId('unit_id')->constrained('units');
            $table->unsignedInteger('qty');
            $table->unsignedInteger('base_qty');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('list_price');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('discount');
            $table->unsignedBigInteger('total');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_lines');
        Schema::dropIfExists('sales');
    }
};

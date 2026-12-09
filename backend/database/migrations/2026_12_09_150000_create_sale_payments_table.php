<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // amount = yang dihitung untuk penjualan; tendered/change hanya untuk tunai.
        // Uang tunai di laci = jumlah amount tunai (kembalian sudah keluar dari uang yang diterima).
        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('method', 16)->index();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('tendered')->nullable();
            $table->unsignedBigInteger('change')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payments');
    }
};

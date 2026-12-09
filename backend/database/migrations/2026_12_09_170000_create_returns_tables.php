<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // shift_id = shift TEMPAT retur diproses: retur tunai mengurangi laci shift itu, bukan shift penjualan asli.
        Schema::create('returns', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('return_no', 40)->unique();
            $table->foreignId('sale_id')->constrained('sales');
            $table->foreignId('shift_id')->constrained('shifts');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('device_id')->constrained('devices');
            $table->timestamp('returned_at')->index();
            $table->unsignedBigInteger('total');
            $table->timestamps();
        });

        Schema::create('return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('returns')->cascadeOnDelete();
            $table->foreignId('sale_line_id')->constrained('sale_lines');
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('amount');
            $table->string('condition', 12); // resellable | damaged (dampak ke stok: Fase 3)
        });

        Schema::create('return_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('returns')->cascadeOnDelete();
            $table->string('method', 16)->index();
            $table->unsignedBigInteger('amount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('return_refunds');
        Schema::dropIfExists('return_lines');
        Schema::dropIfExists('returns');
    }
};

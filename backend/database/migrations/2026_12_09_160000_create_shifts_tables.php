<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Waktu kejadian (opened_at/closed_at/created_at) dari perangkat menentukan jendela shift,
        // bukan waktu tiba di server: operasi offline boleh tiba terlambat dan tidak berurutan.
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('close_client_id', 64)->nullable()->unique();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('device_id')->constrained('devices');
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('opening_float');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('counted_cash')->nullable();
            // yang diklaim perangkat saat menutup; dipakai untuk memastikan semua data sudah tiba
            $table->unsignedInteger('claimed_sales')->nullable();
            $table->unsignedInteger('claimed_movements')->nullable();
            $table->unsignedInteger('claimed_returns')->nullable();
            $table->json('flags')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'closed_at']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->foreignId('shift_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('type', 3);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 200);
            $table->timestamp('created_at');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('shift_id')->nullable()->after('device_id')->constrained('shifts');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_id');
        });
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('shifts');
    }
};

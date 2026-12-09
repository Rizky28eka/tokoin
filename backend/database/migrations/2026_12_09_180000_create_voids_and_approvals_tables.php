<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Token persetujuan sekali pakai. Yang disimpan hanya hash; PIN penyetuju tidak pernah disimpan di mana pun.
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('approver_id')->constrained('users');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('device_id')->constrained('devices');
            $table->string('purpose', 16);
            $table->string('subject', 64);
            $table->timestamp('issued_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        // Satu struk hanya bisa di-void sekali (sale_id unik). Struknya tetap ada dengan status void.
        Schema::create('sale_voids', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->foreignId('sale_id')->unique()->constrained('sales');
            $table->foreignId('shift_id')->constrained('shifts');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('approver_id')->constrained('users');
            $table->foreignId('device_id')->constrained('devices');
            $table->string('reason', 200);
            $table->timestamp('voided_at')->index();
            $table->timestamps();
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->unsignedInteger('claimed_voids')->nullable()->after('claimed_returns');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('claimed_voids');
        });
        Schema::dropIfExists('sale_voids');
        Schema::dropIfExists('approvals');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // batas waktu pesanan: baru = menunggu dijawab; dikonfirmasi/siap = masa tahan stok. Lewat batas = reservasi tidak dihitung lagi.
            $table->timestamp('expires_at')->nullable()->after('consented_at')->index();
            $table->timestamp('confirmed_at')->nullable()->after('expires_at');
            $table->foreignId('confirmed_by')->nullable()->after('confirmed_at')->constrained('users');
            $table->timestamp('ready_at')->nullable()->after('confirmed_by');
            $table->timestamp('cancelled_at')->nullable()->after('ready_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users');
            $table->string('cancel_reason', 150)->nullable()->after('cancelled_by');
            $table->timestamp('expired_at')->nullable()->after('cancel_reason');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['expires_at', 'confirmed_at', 'ready_at', 'cancelled_at', 'cancel_reason', 'expired_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_transactions', function (Blueprint $table) {
            // pembayaran utang dan pengembalian kredit toko yang melibatkan uang: shift penerima (untuk laci) dan metodenya
            $table->foreignId('shift_id')->nullable()->after('user_id')->constrained('shifts');
            $table->string('method', 8)->nullable()->after('shift_id'); // cash | qris
        });
    }

    public function down(): void
    {
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_id');
            $table->dropColumn('method');
        });
    }
};

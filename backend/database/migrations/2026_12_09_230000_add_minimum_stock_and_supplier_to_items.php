<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->unsignedBigInteger('min_stock')->default(0)->after('stock_qty'); // satuan dasar; 0 = tanpa minimum
            $table->foreignId('supplier_id')->nullable()->after('min_stock')->constrained('suppliers'); // pemasok utama
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn('min_stock');
        });
    }
};

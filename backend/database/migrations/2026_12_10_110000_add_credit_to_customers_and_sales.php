<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedBigInteger('credit_limit')->default(0)->after('is_active'); // 0 = tanpa batas yang diberikan: setiap kasbon butuh persetujuan
            $table->unsignedSmallInteger('due_days')->nullable()->after('credit_limit'); // kosong = pakai setting credit_default_due_days
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('customer_group_id')->constrained('customers');
        });
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->date('due_date')->nullable()->after('occurred_at'); // untuk transaksi yang menimbulkan utang (charge, opening_balance)
        });
    }

    public function down(): void
    {
        Schema::table('ledger_transactions', fn (Blueprint $t) => $t->dropColumn('due_date'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('customer_id'));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['credit_limit', 'due_days']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            // salinan cepat dari jumlah (kredit - debit) akun utang pemasok; HANYA boleh diubah oleh App\Support\Ledger.
            // positif = toko berutang ke pemasok, negatif = toko membayar di muka.
            $table->bigInteger('balance')->default(0)->after('is_active');
            $table->unsignedSmallInteger('terms_days')->nullable()->after('lead_time_days'); // tempo pembayaran; kosong = setting supplier_default_terms_days
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('customer_id')->constrained('suppliers'); // hanya untuk akun utang pemasok
            $table->index(['supplier_id', 'account']);
        });

        // Retur ke pemasok: hanya ditambah. Barang keluar dari stok dan utang faktur itu berkurang.
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 48)->unique();
            $table->foreignId('purchase_invoice_id')->constrained('purchase_invoices');
            $table->foreignId('user_id')->constrained('users');
            $table->unsignedBigInteger('total'); // nilai yang dikurangkan dari utang
            $table->string('reason', 150);
            $table->timestamp('returned_at');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('purchase_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained('purchase_returns');
            $table->foreignId('purchase_line_id')->constrained('purchase_lines');
            $table->unsignedInteger('qty'); // dalam satuan baris faktur
            $table->unsignedBigInteger('amount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_lines');
        Schema::dropIfExists('purchase_returns');
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
        });
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['balance', 'terms_days']));
    }
};

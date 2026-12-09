<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('phone', 20)->nullable()->unique();
            $table->string('notes', 200)->nullable();
            $table->boolean('is_active')->default(true);
            // salinan cepat dari jumlah (debit - kredit) akun piutang pelanggan; HANYA boleh diubah oleh App\Support\Ledger
            // dalam transaksi yang sama dengan penulisan entri. positif = pelanggan berutang, negatif = toko berutang.
            $table->bigInteger('balance')->default(0);
            $table->timestamps();
        });

        // Buku besar berpasangan: tiap transaksi punya entri yang jumlah debitnya sama dengan jumlah kreditnya. Hanya ditambah.
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('type', 24);
            $table->string('ref', 64); // asal transaksi; (jenis, rujukan) unik agar operasi yang diulang tidak menulis dua kali
            $table->timestamp('occurred_at')->index(); // waktu KEJADIAN
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('note', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['type', 'ref']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_transaction_id')->constrained('ledger_transactions');
            $table->string('account', 24);
            $table->foreignId('customer_id')->nullable()->constrained('customers'); // hanya untuk akun piutang
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->index(['customer_id', 'account']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('ledger_transactions');
        Schema::dropIfExists('customers');
    }
};

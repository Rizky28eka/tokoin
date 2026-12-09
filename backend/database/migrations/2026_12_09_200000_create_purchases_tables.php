<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('phone', 20)->nullable();
            $table->unsignedSmallInteger('lead_time_days')->default(3); // dipakai saran belanja (3.5)
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Faktur penerimaan: hanya ditambah, tidak diubah. Koreksi memakai retur ke pemasok (4.5) atau koreksi stok.
        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 48)->unique(); // kunci idempotensi: kirim ulang tidak menggandakan stok
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('invoice_no', 60);
            $table->date('invoice_date');
            $table->unsignedBigInteger('total'); // rupiah, harus sama dengan jumlah baris
            $table->timestamp('received_at');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('device_id')->nullable()->constrained('devices');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['supplier_id', 'invoice_no']); // faktur pemasok yang sama tidak boleh diterima dua kali
        });

        Schema::create('purchase_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_invoice_id')->constrained('purchase_invoices');
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('unit_id')->constrained('units');
            $table->unsignedInteger('qty'); // dalam satuan yang tertulis di faktur
            $table->unsignedBigInteger('base_qty'); // satuan dasar
            $table->unsignedBigInteger('line_total'); // rupiah untuk seluruh baris
            $table->unsignedBigInteger('cost_before'); // biaya rata-rata per satuan dasar sebelum dan sesudah: menjelaskan perubahan biaya
            $table->unsignedBigInteger('cost_after');
            $table->json('alerts')->nullable();
            $table->unsignedBigInteger('suggested_price')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_lines');
        Schema::dropIfExists('purchase_invoices');
        Schema::dropIfExists('suppliers');
    }
};

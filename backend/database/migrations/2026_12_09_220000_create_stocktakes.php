<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Opname: hitung buta per rak, dikirim, lalu ditinjau Owner. Stok baru berubah saat Owner menyetujui.
        Schema::create('stocktakes', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 48)->unique();
            $table->string('label', 100); // mis. nama rak
            $table->string('status', 12)->default('open')->index(); // open | submitted | approved | rejected
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('stocktake_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stocktake_id')->constrained('stocktakes');
            $table->foreignId('item_id')->constrained('items');
            $table->bigInteger('counted_qty'); // satuan dasar
            $table->bigInteger('expected_qty'); // stok sistem SAAT dihitung; tidak pernah dikirim ke penghitung
            $table->timestamp('counted_at');
            $table->string('reason', 200)->nullable(); // diisi Owner saat menyetujui
            $table->unique(['stocktake_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_lines');
        Schema::dropIfExists('stocktakes');
    }
};

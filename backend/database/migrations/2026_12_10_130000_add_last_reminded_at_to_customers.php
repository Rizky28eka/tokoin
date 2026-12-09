<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // kapan Owner/Manager terakhir menandai pengingat WhatsApp sudah dikirim (server tidak bisa melihat pengiriman WhatsApp)
            $table->timestamp('last_reminded_at')->nullable()->after('due_days');
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('last_reminded_at'));
    }
};

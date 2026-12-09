<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('is_public')->default(false)->after('tracks_expiry'); // tampil di katalog publik hanya bila Owner memilihnya
            $table->string('public_id', 16)->nullable()->unique()->after('is_public'); // id acak untuk publik; bukan id internal
            $table->string('description', 300)->nullable()->after('public_id');
            $table->string('photo_url', 255)->nullable()->after('description'); // https saja
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn(['is_public', 'public_id', 'description', 'photo_url']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan_masuk', function (Blueprint $table) {
            $table->string('update_kind', 30)->nullable()->after('update_type');
        });
    }

    public function down(): void
    {
        Schema::table('pesan_masuk', function (Blueprint $table) {
            $table->dropColumn('update_kind');
        });
    }
};

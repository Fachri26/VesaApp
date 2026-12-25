<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan_masuk', function (Blueprint $table) {
            $table->string('callback_query_id', 128)->nullable()->after('callback_data');
        });
    }

    public function down(): void
    {
        Schema::table('pesan_masuk', function (Blueprint $table) {
            $table->dropColumn('callback_query_id');
        });
    }
};

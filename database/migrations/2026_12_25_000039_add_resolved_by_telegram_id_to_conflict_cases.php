<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conflict_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('resolved_by_telegram_id')->nullable()->after('resolved_by');
        });
    }

    public function down(): void
    {
        Schema::table('conflict_cases', function (Blueprint $table) {
            $table->dropColumn('resolved_by_telegram_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->timestampTz('updated_at')->nullable();
        });

        DB::statement('UPDATE clients SET updated_at = COALESCE(archived_at, now()) WHERE updated_at IS NULL');
        DB::statement('CREATE INDEX clients_updated_at_index ON clients (updated_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS clients_updated_at_index');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('updated_at');
        });
    }
};

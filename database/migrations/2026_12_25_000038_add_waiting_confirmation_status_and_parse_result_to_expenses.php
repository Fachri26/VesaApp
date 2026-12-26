<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_status_check');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_status_check CHECK (status IN ('sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'))");

        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_paid_on_status_check');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_paid_on_status_check CHECK ((status IN ('belum_dibayar', 'menunggu_konfirmasi')) = (paid_on IS NULL))");

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('parse_result_id')->nullable()->after('schedule_id')->constrained('parse_results')->nullOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX expenses_parse_result_unique ON expenses (parse_result_id) WHERE parse_result_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS expenses_parse_result_unique');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parse_result_id');
        });

        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_paid_on_status_check');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_paid_on_status_check CHECK ((status = 'belum_dibayar') = (paid_on IS NULL))");

        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_status_check');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_status_check CHECK (status IN ('sudah_dibayar', 'belum_dibayar'))");
    }
};

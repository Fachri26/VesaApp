<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->foreignId('parse_result_id')->nullable()->after('contact_id')->constrained('parse_results')->nullOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX schedules_parse_result_unique ON schedules (parse_result_id) WHERE parse_result_id IS NOT NULL');
        DB::statement('CREATE SEQUENCE IF NOT EXISTS expense_code_seq START WITH 1 INCREMENT BY 1');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT USAGE, SELECT ON SEQUENCE expense_code_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS schedules_parse_result_unique');
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parse_result_id');
        });
        DB::statement('DROP SEQUENCE IF EXISTS expense_code_seq');
    }
};

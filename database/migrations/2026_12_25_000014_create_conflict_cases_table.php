<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conflict_cases', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 4);
            $table->string('entry_type', 32);
            $table->unsignedBigInteger('entry_id');
            $table->string('chosen_option', 1)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('parse_result_id')->nullable()->constrained('parse_results')->nullOnDelete();
            $table->jsonb('proposed')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('resolved_at')->nullable();

            $table->index(['entry_type', 'entry_id']);
            $table->index('kind');
        });

        DB::statement("ALTER TABLE conflict_cases ADD CONSTRAINT conflict_cases_kind_check CHECK (kind IN ('K1', 'K2', 'K3', 'K4', 'K5', 'K6', 'K7', 'K8', 'K9', 'K10', 'K11', 'K12'))");
        DB::statement("ALTER TABLE conflict_cases ADD CONSTRAINT conflict_cases_chosen_option_check CHECK (chosen_option IS NULL OR chosen_option IN ('A', 'B', 'C', 'D'))");

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE conflict_cases TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE conflict_cases_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('conflict_cases');
    }
};

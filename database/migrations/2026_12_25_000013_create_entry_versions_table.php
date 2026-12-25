<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_versions', function (Blueprint $table) {
            $table->id();
            $table->string('entry_type', 32);
            $table->unsignedBigInteger('entry_id');
            $table->integer('version');
            $table->foreignId('parse_result_id')->nullable()->constrained('parse_results')->nullOnDelete();
            $table->jsonb('data');
            $table->string('source', 20);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['entry_type', 'entry_id', 'version']);
            $table->index(['entry_type', 'entry_id']);
        });

        DB::statement('ALTER TABLE entry_versions ADD CONSTRAINT entry_versions_version_check CHECK (version >= 1)');
        DB::statement("ALTER TABLE entry_versions ADD CONSTRAINT entry_versions_source_check CHECK (source IN ('bot', 'replay', 'admin', 'system'))");

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE entry_versions FROM vesa_app;
        GRANT SELECT, INSERT ON TABLE entry_versions TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE entry_versions_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_versions');
    }
};

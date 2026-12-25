<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->integer('version');
            $table->jsonb('data');
            $table->text('pdf_path')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['document_id', 'version']);
        });

        DB::statement('ALTER TABLE document_snapshots ADD CONSTRAINT document_snapshots_version_check CHECK (version >= 1)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE document_snapshots TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE document_snapshots_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_snapshots');
    }
};

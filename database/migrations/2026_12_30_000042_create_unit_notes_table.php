<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->text('body');
            $table->boolean('client_visible')->default(false);
            $table->text('author');
            $table->timestampTz('created_at')->useCurrent();

            $table->index('unit_id');
            $table->index('created_at');
        });

        DB::statement('ALTER TABLE unit_notes ADD CONSTRAINT unit_notes_body_check CHECK (char_length(body) BETWEEN 1 AND 2000)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE unit_notes FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE unit_notes TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE unit_notes_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_notes');
    }
};

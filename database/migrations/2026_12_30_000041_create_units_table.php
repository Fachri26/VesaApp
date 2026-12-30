<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE unit_code_seq START WITH 1 INCREMENT BY 1');

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_unit_checklist_valid(p jsonb)
RETURNS boolean
LANGUAGE plpgsql
IMMUTABLE
STRICT
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF jsonb_typeof(p) <> 'object' THEN
        RETURN false;
    END IF;

    IF NOT (p ? 'bawaan' AND p ? 'kurang' AND p ? 'lebih') THEN
        RETURN false;
    END IF;

    IF (SELECT count(*) FROM jsonb_object_keys(p)) <> 3 THEN
        RETURN false;
    END IF;

    IF p->'bawaan' IS DISTINCT FROM '["unit","charger"]'::jsonb THEN
        RETURN false;
    END IF;

    IF jsonb_typeof(p->'kurang') <> 'array' OR jsonb_typeof(p->'lebih') <> 'array' THEN
        RETURN false;
    END IF;

    IF jsonb_array_length(p->'kurang') > 50 OR jsonb_array_length(p->'lebih') > 50 THEN
        RETURN false;
    END IF;

    IF EXISTS (
        SELECT 1
        FROM jsonb_array_elements(p->'kurang') AS e
        WHERE jsonb_typeof(e) <> 'string' OR char_length(e #>> '{}') > 100
    ) THEN
        RETURN false;
    END IF;

    IF EXISTS (
        SELECT 1
        FROM jsonb_array_elements(p->'lebih') AS e
        WHERE jsonb_typeof(e) <> 'string' OR char_length(e #>> '{}') > 100
    ) THEN
        RETURN false;
    END IF;

    RETURN true;
END
$$
SQL);

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->nullOnDelete();
            $table->jsonb('checklist');
            $table->string('status', 32)->default('diterima');
            $table->timestampTz('collected_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('client_id');
            $table->index('schedule_id');
            $table->index('status');
        });

        DB::statement('ALTER SEQUENCE unit_code_seq OWNED BY units.id');
        DB::statement(<<<'SQL'
ALTER TABLE units ALTER COLUMN checklist SET DEFAULT '{"bawaan":["unit","charger"],"kurang":[],"lebih":[]}'::jsonb
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE units ADD CONSTRAINT units_checklist_check CHECK (public.fn_unit_checklist_valid(checklist))
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE units ADD CONSTRAINT units_status_check CHECK (status IN ('diterima', 'diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'))
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE units ADD CONSTRAINT units_version_check CHECK (version >= 1)
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE units ADD CONSTRAINT units_collected_at_status_check CHECK ((status = 'diambil') = (collected_at IS NOT NULL))
SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.fn_unit_checklist_valid(jsonb) FROM PUBLIC');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE units FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE units TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE units_id_seq TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE unit_code_seq TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_unit_checklist_valid(jsonb) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_unit_checklist_valid(jsonb) TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
        DB::statement('DROP FUNCTION IF EXISTS public.fn_unit_checklist_valid(jsonb)');
        DB::statement('DROP SEQUENCE IF EXISTS unit_code_seq');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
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

    IF p->'bawaan' IS DISTINCT FROM '["unit"]'::jsonb THEN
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

        DB::statement(<<<'SQL'
UPDATE units
SET checklist = jsonb_set(checklist, '{bawaan}', '["unit"]'::jsonb, true)
WHERE checklist->'bawaan' IS DISTINCT FROM '["unit"]'::jsonb
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE units ALTER COLUMN checklist SET DEFAULT '{"bawaan":["unit"],"kurang":[],"lebih":[]}'::jsonb
SQL);

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON FUNCTION public.fn_unit_checklist_valid(jsonb) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_unit_checklist_valid(jsonb) TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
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

        DB::statement(<<<'SQL'
UPDATE units
SET checklist = jsonb_set(checklist, '{bawaan}', '["unit","charger"]'::jsonb, true)
WHERE checklist->'bawaan' IS DISTINCT FROM '["unit","charger"]'::jsonb
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE units ALTER COLUMN checklist SET DEFAULT '{"bawaan":["unit","charger"],"kurang":[],"lebih":[]}'::jsonb
SQL);
    }
};

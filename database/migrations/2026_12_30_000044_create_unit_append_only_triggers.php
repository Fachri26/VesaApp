<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
CREATE TABLE public.unit_note_purge_grants (
    id bigserial PRIMARY KEY,
    txid xid8 NOT NULL,
    unit_id bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
)
SQL);
        DB::statement('CREATE INDEX unit_note_purge_grants_tx_unit_idx ON public.unit_note_purge_grants (txid, unit_id)');

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_unit_note_has_purge_grant(p_unit_id bigint)
RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
    SELECT EXISTS (
        SELECT 1
        FROM public.unit_note_purge_grants g
        WHERE g.txid = pg_current_xact_id()
          AND g.unit_id = p_unit_id
    )
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.unit_notes_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF TG_OP = 'UPDATE' THEN
        RAISE EXCEPTION 'UNIT_NOTE_LOCKED: catatan unit bersifat tambah-saja' USING ERRCODE = 'VU001';
    END IF;

    IF TG_OP = 'DELETE' THEN
        IF NOT public.fn_unit_note_has_purge_grant(OLD.unit_id) THEN
            RAISE EXCEPTION 'UNIT_NOTE_LOCKED: catatan unit hanya dapat dihapus oleh purge' USING ERRCODE = 'VU001';
        END IF;
        RETURN OLD;
    END IF;

    RETURN NEW;
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.unit_status_logs_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    RAISE EXCEPTION 'UNIT_STATUS_LOG_LOCKED: riwayat status unit bersifat tambah-saja' USING ERRCODE = 'VU001';
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_purge_unit_notes(p_now timestamptz)
RETURNS TABLE(unit_id bigint, purged_count integer)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_unit record;
    v_count integer;
    v_tx xid8 := pg_current_xact_id();
BEGIN
    FOR v_unit IN
        SELECT u.id
        FROM public.units u
        WHERE u.status = 'diambil'
          AND u.collected_at IS NOT NULL
          AND u.collected_at + interval '7 days' <= p_now
        ORDER BY u.id
        FOR UPDATE
    LOOP
        INSERT INTO public.unit_note_purge_grants (txid, unit_id)
        VALUES (v_tx, v_unit.id);

        DELETE FROM public.unit_notes n WHERE n.unit_id = v_unit.id;
        GET DIAGNOSTICS v_count = ROW_COUNT;

        DELETE FROM public.unit_note_purge_grants g
        WHERE g.txid = v_tx AND g.unit_id = v_unit.id;

        IF v_count > 0 THEN
            INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
            VALUES (
                'system',
                'unit_notes_purged',
                jsonb_build_object('unit_id', v_unit.id, 'count', v_count),
                'unit',
                v_unit.id,
                now()
            );

            unit_id := v_unit.id;
            purged_count := v_count;
            RETURN NEXT;
        END IF;
    END LOOP;

    RETURN;
END
$$
SQL);

        DB::statement('CREATE TRIGGER unit_notes_guard BEFORE UPDATE OR DELETE ON public.unit_notes FOR EACH ROW EXECUTE FUNCTION public.unit_notes_guard()');
        DB::statement('ALTER TABLE public.unit_notes ENABLE ALWAYS TRIGGER unit_notes_guard');

        DB::statement('CREATE TRIGGER unit_status_logs_guard BEFORE UPDATE OR DELETE ON public.unit_status_logs FOR EACH ROW EXECUTE FUNCTION public.unit_status_logs_guard()');
        DB::statement('ALTER TABLE public.unit_status_logs ENABLE ALWAYS TRIGGER unit_status_logs_guard');

        foreach ([
            'public.fn_unit_note_has_purge_grant(bigint)',
            'public.unit_notes_guard()',
            'public.unit_status_logs_guard()',
            'public.fn_purge_unit_notes(timestamptz)',
        ] as $signature) {
            DB::statement("REVOKE ALL ON FUNCTION {$signature} FROM PUBLIC");
        }

        DB::statement('REVOKE ALL ON TABLE public.unit_note_purge_grants FROM PUBLIC');
        DB::statement('REVOKE ALL ON SEQUENCE public.unit_note_purge_grants_id_seq FROM PUBLIC');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE public.unit_note_purge_grants FROM vesa_app;
        REVOKE ALL ON SEQUENCE public.unit_note_purge_grants_id_seq FROM vesa_app;

        REVOKE ALL ON FUNCTION public.fn_unit_note_has_purge_grant(bigint) FROM vesa_app;
        REVOKE ALL ON FUNCTION public.unit_notes_guard() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.unit_status_logs_guard() FROM vesa_app;

        REVOKE ALL ON FUNCTION public.fn_purge_unit_notes(timestamptz) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_purge_unit_notes(timestamptz) TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS unit_notes_guard ON public.unit_notes');
        DB::statement('DROP TRIGGER IF EXISTS unit_status_logs_guard ON public.unit_status_logs');

        foreach ([
            'public.fn_purge_unit_notes(timestamptz)',
            'public.unit_status_logs_guard()',
            'public.unit_notes_guard()',
            'public.fn_unit_note_has_purge_grant(bigint)',
        ] as $signature) {
            DB::statement("DROP FUNCTION IF EXISTS {$signature}");
        }

        DB::statement('DROP TABLE IF EXISTS public.unit_note_purge_grants');
    }
};

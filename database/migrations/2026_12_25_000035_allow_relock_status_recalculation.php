<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.documents_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'Draft' THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen bukan Draft tidak dapat dihapus' USING ERRCODE = 'VD001';
        END IF;
        RETURN OLD;
    END IF;

    -- UPDATE: identitas dan waktu pembuatan tidak pernah berubah.
    IF NEW.id IS DISTINCT FROM OLD.id OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: identitas dokumen tidak dapat diubah' USING ERRCODE = 'VD001';
    END IF;

    IF OLD.number IS NOT NULL AND NEW.number IS DISTINCT FROM OLD.number THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: nomor dokumen tidak dapat diubah' USING ERRCODE = 'VD001';
    END IF;

    IF OLD.status = 'Draft' THEN
        IF NEW.number IS NOT NULL OR NEW.status <> 'Draft' THEN
            IF NOT public.fn_document_has_grant(OLD.id, 'finalisasi') THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi memerlukan izin' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.number IS NULL OR NEW.status = 'Draft' THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: perubahan finalisasi tidak lengkap' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.version IS DISTINCT FROM OLD.version + 1 OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi harus menaikkan versi' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.type IS DISTINCT FROM OLD.type OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi tidak boleh mengubah jenis atau kunci' USING ERRCODE = 'VD001';
            END IF;
        ELSE
            IF NEW.type IS DISTINCT FROM OLD.type OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: jenis dan kunci dokumen Draft tidak dapat diubah' USING ERRCODE = 'VD001';
            END IF;
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.unlocked_at IS NULL THEN
        IF public.fn_document_has_grant(OLD.id, 'transisi')
            OR public.fn_document_has_grant(OLD.id, 'pembayaran') THEN
            IF NEW.version IS DISTINCT FROM OLD.version + 1
                OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
                OR NEW.id IS DISTINCT FROM OLD.id
                OR NEW.type IS DISTINCT FROM OLD.type
                OR NEW.number IS DISTINCT FROM OLD.number
                OR NEW.client_id IS DISTINCT FROM OLD.client_id
                OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
                OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
                OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
                OR NEW.subject IS DISTINCT FROM OLD.subject
                OR NEW.job_location IS DISTINCT FROM OLD.job_location
                OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
                OR NEW.due_on IS DISTINCT FROM OLD.due_on
                OR NEW.discount IS DISTINCT FROM OLD.discount
                OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
                OR NEW.total IS DISTINCT FROM OLD.total
                OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
                OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
                OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
                OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
                OR NEW.warranty IS DISTINCT FROM OLD.warranty
                OR NEW.notes IS DISTINCT FROM OLD.notes
                OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by
                OR NEW.created_at IS DISTINCT FROM OLD.created_at
            THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: mode transisi/pembayaran hanya boleh mengubah status, version, updated_at' USING ERRCODE = 'VD001';
            END IF;
            RETURN NEW;
        ELSIF public.fn_document_has_grant(OLD.id, 'buka_kunci') THEN
            IF NEW.unlocked_at IS NULL
                OR NEW.unlocked_by IS NULL
                OR NEW.version IS DISTINCT FROM OLD.version + 1
                OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
                OR NEW.id IS DISTINCT FROM OLD.id
                OR NEW.type IS DISTINCT FROM OLD.type
                OR NEW.status IS DISTINCT FROM OLD.status
                OR NEW.number IS DISTINCT FROM OLD.number
                OR NEW.client_id IS DISTINCT FROM OLD.client_id
                OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
                OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
                OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
                OR NEW.subject IS DISTINCT FROM OLD.subject
                OR NEW.job_location IS DISTINCT FROM OLD.job_location
                OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
                OR NEW.due_on IS DISTINCT FROM OLD.due_on
                OR NEW.discount IS DISTINCT FROM OLD.discount
                OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
                OR NEW.total IS DISTINCT FROM OLD.total
                OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
                OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
                OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
                OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
                OR NEW.warranty IS DISTINCT FROM OLD.warranty
                OR NEW.notes IS DISTINCT FROM OLD.notes
                OR NEW.created_at IS DISTINCT FROM OLD.created_at
            THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: mode buka_kunci hanya boleh mengisi unlocked_at, unlocked_by, version, updated_at' USING ERRCODE = 'VD001';
            END IF;
            RETURN NEW;
        ELSE
            RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen terkunci' USING ERRCODE = 'VD001';
        END IF;
    END IF;

    -- Dokumen sedang dibuka kuncinya.
    IF NEW.unlocked_at IS NULL AND public.fn_document_has_grant(OLD.id, 'finalisasi') THEN
        IF NEW.unlocked_by IS NOT NULL
            OR NEW.version IS DISTINCT FROM OLD.version + 1
            OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
            OR NEW.id IS DISTINCT FROM OLD.id
            OR NEW.type IS DISTINCT FROM OLD.type
            OR NEW.number IS DISTINCT FROM OLD.number
            OR NEW.client_id IS DISTINCT FROM OLD.client_id
            OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
            OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
            OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
            OR NEW.subject IS DISTINCT FROM OLD.subject
            OR NEW.job_location IS DISTINCT FROM OLD.job_location
            OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
            OR NEW.due_on IS DISTINCT FROM OLD.due_on
            OR NEW.discount IS DISTINCT FROM OLD.discount
            OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
            OR NEW.total IS DISTINCT FROM OLD.total
            OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
            OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
            OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
            OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
            OR NEW.warranty IS DISTINCT FROM OLD.warranty
            OR NEW.notes IS DISTINCT FROM OLD.notes
            OR NEW.created_at IS DISTINCT FROM OLD.created_at
        THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi ulang hanya boleh mengunci kembali dan menaikkan versi' USING ERRCODE = 'VD001';
        END IF;

        IF NEW.status IS DISTINCT FROM OLD.status AND (
            OLD.type <> 'invoice'
            OR OLD.status = 'Dibatalkan'
            OR NEW.status NOT IN ('Terkirim', 'Dibayar sebagian', 'Lunas')
        ) THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: status hanya dapat dihitung ulang untuk invoice aktif' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    ELSIF public.fn_document_has_grant(OLD.id, 'sunting') THEN
        IF NEW.version IS DISTINCT FROM OLD.version + 1
            OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
            OR NEW.id IS DISTINCT FROM OLD.id
            OR NEW.type IS DISTINCT FROM OLD.type
            OR NEW.status IS DISTINCT FROM OLD.status
            OR NEW.number IS DISTINCT FROM OLD.number
            OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
            OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by
            OR NEW.created_at IS DISTINCT FROM OLD.created_at
        THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: mode sunting harus menaikkan versi tanpa mengubah status/nomor' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    ELSE
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen menunggu sunting dengan izin' USING ERRCODE = 'VD001';
    END IF;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_relock(
    p_document_id bigint,
    p_data jsonb,
    p_pdf_path text,
    p_actor text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_new_version integer;
    v_target_status text;
    v_net numeric;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_data IS NULL THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: data snapshot wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' OR v_doc.unlocked_at IS NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen tidak sedang dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    v_target_status := v_doc.status;

    IF v_doc.type = 'invoice' AND v_doc.status <> 'Dibatalkan' THEN
        SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
          INTO v_net
          FROM public.payments
          WHERE invoice_id = p_document_id;

        IF v_net <= 0 THEN
            v_target_status := 'Terkirim';
        ELSIF v_net < v_doc.total THEN
            v_target_status := 'Dibayar sebagian';
        ELSE
            v_target_status := 'Lunas';
        END IF;
    END IF;

    v_new_version := v_doc.version + 1;

    INSERT INTO public.document_snapshots (document_id, version, data, pdf_path, created_at)
    VALUES (p_document_id, v_new_version, p_data, p_pdf_path, now());

    UPDATE public.documents
       SET status = v_target_status,
           unlocked_at = NULL,
           unlocked_by = NULL,
           version = v_new_version,
           updated_at = clock_timestamp()
     WHERE id = p_document_id;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_finalize(
    p_document_id bigint,
    p_number text,
    p_data jsonb,
    p_pdf_path text,
    p_actor text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_new_version integer;
    v_target_status text;
    v_net numeric;
    v_grant_number text;
    v_prev_data jsonb;
    v_diff jsonb;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_number IS NULL OR btrim(p_number) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: nomor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_data IS NULL THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: data snapshot wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' THEN
        SELECT g.payload->>'number'
          INTO v_grant_number
          FROM public.document_edit_grants g
         WHERE g.txid = pg_current_xact_id()
           AND g.document_id = p_document_id
           AND g.mode = 'finalisasi'
         ORDER BY g.id DESC
         LIMIT 1;

        IF v_grant_number IS NULL OR v_grant_number <> p_number THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: nomor tidak sesuai hasil alokasi' USING ERRCODE = 'VD001';
        END IF;

        IF v_doc.type = 'quote' THEN
            v_target_status := 'Terkirim';
        ELSIF v_doc.type = 'receipt' THEN
            v_target_status := 'Terbit';
        ELSE
            SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
              INTO v_net
              FROM public.payments
              WHERE invoice_id = p_document_id;

            IF v_net <= 0 THEN
                v_target_status := 'Terkirim';
            ELSIF v_net < v_doc.total THEN
                v_target_status := 'Dibayar sebagian';
            ELSE
                v_target_status := 'Lunas';
            END IF;
        END IF;

        v_new_version := v_doc.version + 1;

        INSERT INTO public.document_snapshots (document_id, version, data, pdf_path, created_at)
        VALUES (p_document_id, v_new_version, p_data, p_pdf_path, now());

        UPDATE public.documents
           SET number = p_number,
               status = v_target_status,
               version = v_new_version,
               updated_at = clock_timestamp()
         WHERE id = p_document_id;

        INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
        VALUES (
            p_actor,
            'finalized',
            jsonb_build_object('number', p_number, 'status', v_target_status, 'version', v_new_version),
            'document',
            p_document_id,
            now()
        );
    ELSIF v_doc.unlocked_at IS NOT NULL THEN
        IF v_doc.number IS DISTINCT FROM p_number THEN
            RAISE EXCEPTION 'VALIDATION_FAILED: nomor dokumen terkunci tidak dapat berubah' USING ERRCODE = 'VD004';
        END IF;

        SELECT s.data
          INTO v_prev_data
          FROM public.document_snapshots s
         WHERE s.document_id = p_document_id
         ORDER BY s.version DESC
         LIMIT 1;

        v_target_status := v_doc.status;

        IF v_doc.type = 'invoice' AND v_doc.status <> 'Dibatalkan' THEN
            SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
              INTO v_net
              FROM public.payments
              WHERE invoice_id = p_document_id;

            IF v_net <= 0 THEN
                v_target_status := 'Terkirim';
            ELSIF v_net < v_doc.total THEN
                v_target_status := 'Dibayar sebagian';
            ELSE
                v_target_status := 'Lunas';
            END IF;
        END IF;

        WITH keys AS (
            SELECT jsonb_object_keys(p_data) AS k
            UNION
            SELECT jsonb_object_keys(COALESCE(v_prev_data, '{}'::jsonb)) AS k
        )
        SELECT COALESCE(
            jsonb_object_agg(k, jsonb_build_object('from', v_prev_data->k, 'to', p_data->k)),
            '{}'::jsonb
        )
          INTO v_diff
          FROM keys
         WHERE v_prev_data->k IS DISTINCT FROM p_data->k;

        PERFORM public.fn_document_add_grant(
            p_document_id,
            'finalisasi',
            p_actor,
            'finalisasi ulang',
            jsonb_build_object('number', p_number)
        );

        PERFORM public.fn_document_relock(p_document_id, p_data, p_pdf_path, p_actor);

        v_new_version := v_doc.version + 1;

        INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
        VALUES (
            p_actor,
            'refinalized',
            jsonb_build_object(
                'number', p_number,
                'status', jsonb_build_object('from', v_doc.status, 'to', v_target_status),
                'version', v_new_version,
                'diff', COALESCE(v_diff, '{}'::jsonb)
            ),
            'document',
            p_document_id,
            now()
        );
    ELSE
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen sudah final' USING ERRCODE = 'VD001';
    END IF;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_unlock(
    p_document_id bigint,
    p_actor text,
    p_reason text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_new_version integer;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_reason IS NULL OR btrim(p_reason) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: alasan wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' THEN
        RAISE EXCEPTION 'INVALID_TRANSITION: dokumen Draft tidak dapat dibuka kuncinya' USING ERRCODE = 'VD002';
    END IF;

    IF v_doc.unlocked_at IS NOT NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen sudah dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    PERFORM public.fn_document_add_grant(p_document_id, 'buka_kunci', p_actor, p_reason, NULL);

    v_new_version := v_doc.version + 1;

    UPDATE public.documents
       SET unlocked_at = now(),
           unlocked_by = p_actor,
           version = v_new_version,
           updated_at = clock_timestamp()
     WHERE id = p_document_id;

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        p_actor,
        'unlocked',
        jsonb_build_object('reason', p_reason, 'unlocked_by', p_actor, 'version', v_new_version),
        'document',
        p_document_id,
        now()
    );
END
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.documents_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'Draft' THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen bukan Draft tidak dapat dihapus' USING ERRCODE = 'VD001';
        END IF;
        RETURN OLD;
    END IF;

    IF NEW.id IS DISTINCT FROM OLD.id OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: identitas dokumen tidak dapat diubah' USING ERRCODE = 'VD001';
    END IF;

    IF OLD.number IS NOT NULL AND NEW.number IS DISTINCT FROM OLD.number THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: nomor dokumen tidak dapat diubah' USING ERRCODE = 'VD001';
    END IF;

    IF OLD.status = 'Draft' THEN
        IF NEW.number IS NOT NULL OR NEW.status <> 'Draft' THEN
            IF NOT public.fn_document_has_grant(OLD.id, 'finalisasi') THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi memerlukan izin' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.number IS NULL OR NEW.status = 'Draft' THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: perubahan finalisasi tidak lengkap' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.version IS DISTINCT FROM OLD.version + 1 OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi harus menaikkan versi' USING ERRCODE = 'VD001';
            END IF;
            IF NEW.type IS DISTINCT FROM OLD.type OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi tidak boleh mengubah jenis atau kunci' USING ERRCODE = 'VD001';
            END IF;
        ELSE
            IF NEW.type IS DISTINCT FROM OLD.type OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: jenis dan kunci dokumen Draft tidak dapat diubah' USING ERRCODE = 'VD001';
            END IF;
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.unlocked_at IS NULL THEN
        IF public.fn_document_has_grant(OLD.id, 'transisi')
            OR public.fn_document_has_grant(OLD.id, 'pembayaran') THEN
            IF NEW.version IS DISTINCT FROM OLD.version + 1
                OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
                OR NEW.id IS DISTINCT FROM OLD.id
                OR NEW.type IS DISTINCT FROM OLD.type
                OR NEW.number IS DISTINCT FROM OLD.number
                OR NEW.client_id IS DISTINCT FROM OLD.client_id
                OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
                OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
                OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
                OR NEW.subject IS DISTINCT FROM OLD.subject
                OR NEW.job_location IS DISTINCT FROM OLD.job_location
                OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
                OR NEW.due_on IS DISTINCT FROM OLD.due_on
                OR NEW.discount IS DISTINCT FROM OLD.discount
                OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
                OR NEW.total IS DISTINCT FROM OLD.total
                OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
                OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
                OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
                OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
                OR NEW.warranty IS DISTINCT FROM OLD.warranty
                OR NEW.notes IS DISTINCT FROM OLD.notes
                OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
                OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by
                OR NEW.created_at IS DISTINCT FROM OLD.created_at
            THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: mode transisi/pembayaran hanya boleh mengubah status, version, updated_at' USING ERRCODE = 'VD001';
            END IF;
            RETURN NEW;
        ELSIF public.fn_document_has_grant(OLD.id, 'buka_kunci') THEN
            IF NEW.unlocked_at IS NULL
                OR NEW.unlocked_by IS NULL
                OR NEW.version IS DISTINCT FROM OLD.version + 1
                OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
                OR NEW.id IS DISTINCT FROM OLD.id
                OR NEW.type IS DISTINCT FROM OLD.type
                OR NEW.status IS DISTINCT FROM OLD.status
                OR NEW.number IS DISTINCT FROM OLD.number
                OR NEW.client_id IS DISTINCT FROM OLD.client_id
                OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
                OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
                OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
                OR NEW.subject IS DISTINCT FROM OLD.subject
                OR NEW.job_location IS DISTINCT FROM OLD.job_location
                OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
                OR NEW.due_on IS DISTINCT FROM OLD.due_on
                OR NEW.discount IS DISTINCT FROM OLD.discount
                OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
                OR NEW.total IS DISTINCT FROM OLD.total
                OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
                OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
                OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
                OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
                OR NEW.warranty IS DISTINCT FROM OLD.warranty
                OR NEW.notes IS DISTINCT FROM OLD.notes
                OR NEW.created_at IS DISTINCT FROM OLD.created_at
            THEN
                RAISE EXCEPTION 'DOCUMENT_LOCKED: mode buka_kunci hanya boleh mengisi unlocked_at, unlocked_by, version, updated_at' USING ERRCODE = 'VD001';
            END IF;
            RETURN NEW;
        ELSE
            RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen terkunci' USING ERRCODE = 'VD001';
        END IF;
    END IF;

    IF NEW.unlocked_at IS NULL AND public.fn_document_has_grant(OLD.id, 'finalisasi') THEN
        IF NEW.unlocked_at IS NOT NULL
            OR NEW.unlocked_by IS NOT NULL
            OR NEW.version IS DISTINCT FROM OLD.version + 1
            OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
            OR NEW.id IS DISTINCT FROM OLD.id
            OR NEW.type IS DISTINCT FROM OLD.type
            OR NEW.status IS DISTINCT FROM OLD.status
            OR NEW.number IS DISTINCT FROM OLD.number
            OR NEW.client_id IS DISTINCT FROM OLD.client_id
            OR NEW.contact_id IS DISTINCT FROM OLD.contact_id
            OR NEW.schedule_id IS DISTINCT FROM OLD.schedule_id
            OR NEW.source_quote_id IS DISTINCT FROM OLD.source_quote_id
            OR NEW.subject IS DISTINCT FROM OLD.subject
            OR NEW.job_location IS DISTINCT FROM OLD.job_location
            OR NEW.issued_on IS DISTINCT FROM OLD.issued_on
            OR NEW.due_on IS DISTINCT FROM OLD.due_on
            OR NEW.discount IS DISTINCT FROM OLD.discount
            OR NEW.tax_percent IS DISTINCT FROM OLD.tax_percent
            OR NEW.total IS DISTINCT FROM OLD.total
            OR NEW.work_completed_on IS DISTINCT FROM OLD.work_completed_on
            OR NEW.valid_until IS DISTINCT FROM OLD.valid_until
            OR NEW.estimated_days IS DISTINCT FROM OLD.estimated_days
            OR NEW.payment_terms IS DISTINCT FROM OLD.payment_terms
            OR NEW.warranty IS DISTINCT FROM OLD.warranty
            OR NEW.notes IS DISTINCT FROM OLD.notes
            OR NEW.created_at IS DISTINCT FROM OLD.created_at
        THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: finalisasi ulang hanya boleh mengunci kembali dan menaikkan versi' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    ELSIF public.fn_document_has_grant(OLD.id, 'sunting') THEN
        IF NEW.version IS DISTINCT FROM OLD.version + 1
            OR NEW.updated_at IS NOT DISTINCT FROM OLD.updated_at
            OR NEW.id IS DISTINCT FROM OLD.id
            OR NEW.type IS DISTINCT FROM OLD.type
            OR NEW.status IS DISTINCT FROM OLD.status
            OR NEW.number IS DISTINCT FROM OLD.number
            OR NEW.unlocked_at IS DISTINCT FROM OLD.unlocked_at
            OR NEW.unlocked_by IS DISTINCT FROM OLD.unlocked_by
            OR NEW.created_at IS DISTINCT FROM OLD.created_at
        THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: mode sunting harus menaikkan versi tanpa mengubah status/nomor' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    ELSE
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen menunggu sunting dengan izin' USING ERRCODE = 'VD001';
    END IF;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_relock(
    p_document_id bigint,
    p_data jsonb,
    p_pdf_path text,
    p_actor text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_new_version integer;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_data IS NULL THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: data snapshot wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' OR v_doc.unlocked_at IS NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen tidak sedang dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    v_new_version := v_doc.version + 1;

    INSERT INTO public.document_snapshots (document_id, version, data, pdf_path, created_at)
    VALUES (p_document_id, v_new_version, p_data, p_pdf_path, now());

    UPDATE public.documents
       SET unlocked_at = NULL,
           unlocked_by = NULL,
           version = v_new_version,
           updated_at = clock_timestamp()
     WHERE id = p_document_id;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_finalize(
    p_document_id bigint,
    p_number text,
    p_data jsonb,
    p_pdf_path text,
    p_actor text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_new_version integer;
    v_target_status text;
    v_net numeric;
    v_grant_number text;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_number IS NULL OR btrim(p_number) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: nomor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_data IS NULL THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: data snapshot wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' THEN
        SELECT g.payload->>'number'
          INTO v_grant_number
          FROM public.document_edit_grants g
         WHERE g.txid = pg_current_xact_id()
           AND g.document_id = p_document_id
           AND g.mode = 'finalisasi'
         ORDER BY g.id DESC
         LIMIT 1;

        IF v_grant_number IS NULL OR v_grant_number <> p_number THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: nomor tidak sesuai hasil alokasi' USING ERRCODE = 'VD001';
        END IF;

        IF v_doc.type = 'quote' THEN
            v_target_status := 'Terkirim';
        ELSIF v_doc.type = 'receipt' THEN
            v_target_status := 'Terbit';
        ELSE
            SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
              INTO v_net
              FROM public.payments
              WHERE invoice_id = p_document_id;

            IF v_net <= 0 THEN
                v_target_status := 'Terkirim';
            ELSIF v_net < v_doc.total THEN
                v_target_status := 'Dibayar sebagian';
            ELSE
                v_target_status := 'Lunas';
            END IF;
        END IF;

        v_new_version := v_doc.version + 1;

        INSERT INTO public.document_snapshots (document_id, version, data, pdf_path, created_at)
        VALUES (p_document_id, v_new_version, p_data, p_pdf_path, now());

        UPDATE public.documents
           SET number = p_number,
               status = v_target_status,
               version = v_new_version,
               updated_at = clock_timestamp()
         WHERE id = p_document_id;

        INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
        VALUES (
            p_actor,
            'finalized',
            jsonb_build_object('number', p_number, 'status', v_target_status, 'version', v_new_version),
            'document',
            p_document_id,
            now()
        );
    ELSIF v_doc.unlocked_at IS NOT NULL THEN
        IF v_doc.number IS DISTINCT FROM p_number THEN
            RAISE EXCEPTION 'VALIDATION_FAILED: nomor dokumen terkunci tidak dapat berubah' USING ERRCODE = 'VD004';
        END IF;

        PERFORM public.fn_document_add_grant(
            p_document_id,
            'finalisasi',
            p_actor,
            'finalisasi ulang',
            jsonb_build_object('number', p_number)
        );

        PERFORM public.fn_document_relock(p_document_id, p_data, p_pdf_path, p_actor);

        v_new_version := v_doc.version + 1;

        INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
        VALUES (
            p_actor,
            'refinalized',
            jsonb_build_object('number', p_number, 'status', v_doc.status, 'version', v_new_version),
            'document',
            p_document_id,
            now()
        );
    ELSE
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen sudah final' USING ERRCODE = 'VD001';
    END IF;
END
$$;
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_unlock(
    p_document_id bigint,
    p_actor text,
    p_reason text
)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_reason IS NULL OR btrim(p_reason) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: alasan wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' THEN
        RAISE EXCEPTION 'INVALID_TRANSITION: dokumen Draft tidak dapat dibuka kuncinya' USING ERRCODE = 'VD002';
    END IF;

    IF v_doc.unlocked_at IS NOT NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen sudah dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    PERFORM public.fn_document_add_grant(p_document_id, 'buka_kunci', p_actor, p_reason, NULL);

    UPDATE public.documents
       SET unlocked_at = now(),
           unlocked_by = p_actor,
           version = v_doc.version + 1,
           updated_at = clock_timestamp()
     WHERE id = p_document_id;

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        p_actor,
        'unlocked',
        jsonb_build_object('reason', p_reason, 'unlocked_by', p_actor),
        'document',
        p_document_id,
        now()
    );
END
$$;
SQL);
    }
};

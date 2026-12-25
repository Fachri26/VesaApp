<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Presisi mikrodetik agar perubahan updated_at dalam transaksi yang sama dapat dibedakan trigger.
        DB::statement('ALTER TABLE public.documents ALTER COLUMN updated_at TYPE timestamptz(6)');

        DB::statement(<<<'SQL'
CREATE TABLE public.document_edit_grants (
    id bigserial PRIMARY KEY,
    txid xid8 NOT NULL,
    document_id bigint NULL,
    mode text NOT NULL,
    actor text NOT NULL,
    reason text NULL,
    payload jsonb NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT document_edit_grants_mode_check CHECK (mode IN ('finalisasi', 'transisi', 'pembayaran', 'buka_kunci', 'sunting'))
)
SQL);
        DB::statement('CREATE INDEX document_edit_grants_tx_doc_idx ON public.document_edit_grants (txid, document_id, mode)');
        DB::statement('CREATE INDEX document_edit_grants_created_at_idx ON public.document_edit_grants (created_at)');

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_has_grant(p_document_id bigint, p_mode text)
RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
    SELECT EXISTS (
        SELECT 1
        FROM public.document_edit_grants g
        WHERE g.txid = pg_current_xact_id()
          AND g.document_id IS NOT DISTINCT FROM p_document_id
          AND g.mode = p_mode
    )
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_add_grant(
    p_document_id bigint,
    p_mode text,
    p_actor text,
    p_reason text,
    p_payload jsonb DEFAULT NULL
)
RETURNS void
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
    INSERT INTO public.document_edit_grants (txid, document_id, mode, actor, reason, payload)
    VALUES (pg_current_xact_id(), p_document_id, p_mode, p_actor, p_reason, p_payload)
$$
SQL);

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
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_items_allowed(p_document_id bigint)
RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
    SELECT EXISTS (
        SELECT 1
        FROM public.documents d
        WHERE d.id = p_document_id
          AND (
              d.status = 'Draft'
              OR (d.unlocked_at IS NOT NULL AND public.fn_document_has_grant(d.id, 'sunting'))
          )
    )
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.document_items_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NOT public.fn_document_items_allowed(NEW.document_id) THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: item dokumen terkunci' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    ELSIF TG_OP = 'DELETE' THEN
        IF NOT public.fn_document_items_allowed(OLD.document_id) THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: item dokumen terkunci' USING ERRCODE = 'VD001';
        END IF;
        RETURN OLD;
    ELSE
        IF NOT public.fn_document_items_allowed(OLD.document_id)
            OR (NEW.document_id IS DISTINCT FROM OLD.document_id AND NOT public.fn_document_items_allowed(NEW.document_id)) THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: item dokumen terkunci' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    END IF;
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.document_snapshots_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NOT public.fn_document_has_grant(NEW.document_id, 'finalisasi') THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: snapshot hanya dibuat lewat finalisasi' USING ERRCODE = 'VD001';
        END IF;
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'DOCUMENT_LOCKED: snapshot bersifat abadi' USING ERRCODE = 'VD001';
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.payments_guard()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_status text;
    v_type text;
BEGIN
    IF TG_OP = 'UPDATE' OR TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: pembayaran bersifat tambah-saja' USING ERRCODE = 'VD003';
    END IF;

    IF NEW.reversal_of_id IS NOT NULL THEN
        IF NOT public.fn_document_has_grant(NEW.invoice_id, 'pembayaran') THEN
            RAISE EXCEPTION 'DOCUMENT_LOCKED: pembalik pembayaran memerlukan izin' USING ERRCODE = 'VD001';
        END IF;

        IF NEW.invoice_id IS NOT NULL THEN
            SELECT status, type INTO v_status, v_type FROM public.documents WHERE id = NEW.invoice_id FOR SHARE;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'PAYMENT_REJECTED: invoice tidak ditemukan' USING ERRCODE = 'VD003';
            END IF;
            IF v_type <> 'invoice' THEN
                RAISE EXCEPTION 'PAYMENT_REJECTED: pembayaran hanya untuk invoice' USING ERRCODE = 'VD003';
            END IF;
            IF v_status = 'Dibatalkan' THEN
                RAISE EXCEPTION 'PAYMENT_REJECTED: invoice dibatalkan tidak menerima pembalik' USING ERRCODE = 'VD003';
            END IF;
        END IF;

        RETURN NEW;
    END IF;

    IF NEW.invoice_id IS NOT NULL THEN
        SELECT status, type INTO v_status, v_type FROM public.documents WHERE id = NEW.invoice_id FOR SHARE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'PAYMENT_REJECTED: invoice tidak ditemukan' USING ERRCODE = 'VD003';
        END IF;
        IF v_type <> 'invoice' THEN
            RAISE EXCEPTION 'PAYMENT_REJECTED: pembayaran hanya untuk invoice' USING ERRCODE = 'VD003';
        END IF;
        IF v_status NOT IN ('Draft', 'Terkirim', 'Menunggu Cair', 'Dibayar sebagian') THEN
            RAISE EXCEPTION 'PAYMENT_REJECTED: invoice berstatus % tidak menerima pembayaran', v_status USING ERRCODE = 'VD003';
        END IF;
    END IF;

    RETURN NEW;
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.payments_after_insert()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_net numeric;
    v_non_overpay_net numeric;
    v_new_status text;
    v_actor text := 'system';
BEGIN
    IF NEW.invoice_id IS NULL THEN
        RETURN NEW;
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = NEW.invoice_id FOR UPDATE;
    IF NOT FOUND THEN
        RETURN NEW;
    END IF;

    SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
      INTO v_net
      FROM public.payments
      WHERE invoice_id = NEW.invoice_id;

    SELECT COALESCE(SUM(
        CASE
            WHEN reversal_of_id IS NULL AND NOT is_overpayment THEN amount
            WHEN reversal_of_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM public.payments o
                WHERE o.id = public.payments.reversal_of_id AND NOT o.is_overpayment
            ) THEN -amount
            ELSE 0
        END
    ), 0)
      INTO v_non_overpay_net
      FROM public.payments
      WHERE invoice_id = NEW.invoice_id;

    IF v_net > v_doc.total AND v_non_overpay_net > v_doc.total THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: kelebihan bayar harus ditandai is_overpayment' USING ERRCODE = 'VD003';
    END IF;

    IF v_doc.status = 'Draft' THEN
        INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
        VALUES (
            v_actor,
            'payment_recorded',
            jsonb_build_object(
                'payment_id', NEW.id,
                'invoice_id', NEW.invoice_id,
                'amount', NEW.amount,
                'is_overpayment', NEW.is_overpayment,
                'reversal_of_id', NEW.reversal_of_id,
                'net', v_net,
                'status', jsonb_build_object('from', v_doc.status, 'to', v_doc.status)
            ),
            'document',
            NEW.invoice_id,
            now()
        );
        RETURN NEW;
    END IF;

    IF v_doc.status = 'Dibatalkan' THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: invoice dibatalkan tidak menerima pembayaran' USING ERRCODE = 'VD003';
    END IF;

    IF v_net <= 0 THEN
        v_new_status := 'Terkirim';
    ELSIF v_net < v_doc.total THEN
        v_new_status := 'Dibayar sebagian';
    ELSE
        v_new_status := 'Lunas';
    END IF;

    PERFORM public.fn_document_add_grant(
        NEW.invoice_id,
        'pembayaran',
        v_actor,
        'pencatatan pembayaran',
        jsonb_build_object('payment_id', NEW.id)
    );

    UPDATE public.documents
       SET status = v_new_status,
           version = v_doc.version + 1,
           updated_at = clock_timestamp()
     WHERE id = NEW.invoice_id;

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        v_actor,
        'payment_recorded',
        jsonb_build_object(
            'payment_id', NEW.id,
            'invoice_id', NEW.invoice_id,
            'amount', NEW.amount,
            'is_overpayment', NEW.is_overpayment,
            'reversal_of_id', NEW.reversal_of_id,
            'net', v_net,
            'status', jsonb_build_object('from', v_doc.status, 'to', v_new_status)
        ),
        'document',
        NEW.invoice_id,
        now()
    );

    RETURN NEW;
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_allocate_number(p_document_id bigint, p_actor text)
RETURNS text
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_doc public.documents%ROWTYPE;
    v_year integer;
    v_month integer;
    v_number integer;
    v_prefix text;
    v_result text;
    v_romans text[] := ARRAY['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status <> 'Draft' OR v_doc.number IS NOT NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: nomor hanya untuk dokumen Draft' USING ERRCODE = 'VD001';
    END IF;

    v_year := EXTRACT(YEAR FROM v_doc.issued_on)::integer;
    v_month := EXTRACT(MONTH FROM v_doc.issued_on)::integer;

    INSERT INTO public.document_counters (type, year, last_number)
    VALUES (v_doc.type, v_year, 1)
    ON CONFLICT (type, year)
    DO UPDATE SET last_number = public.document_counters.last_number + 1
    RETURNING last_number INTO v_number;

    v_prefix := CASE v_doc.type
        WHEN 'quote' THEN 'SP-'
        WHEN 'receipt' THEN 'KW-'
        ELSE ''
    END;

    v_result := v_prefix || lpad(v_number::text, 3, '0') || '/VC/' || v_romans[v_month] || '/' || v_year::text;

    PERFORM public.fn_document_add_grant(
        p_document_id,
        'finalisasi',
        p_actor,
        'alokasi nomor',
        jsonb_build_object('number', v_result)
    );

    RETURN v_result;
END
$$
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
$$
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
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_transition(
    p_document_id bigint,
    p_to text,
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
    v_allowed boolean := false;
    v_net numeric;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_to IS NULL OR btrim(p_to) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: status tujuan wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_doc FROM public.documents WHERE id = p_document_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: dokumen tidak ditemukan' USING ERRCODE = 'VD004';
    END IF;

    IF v_doc.status = 'Draft' THEN
        RAISE EXCEPTION 'INVALID_TRANSITION: Draft -> % hanya lewat finalisasi', p_to USING ERRCODE = 'VD002';
    END IF;

    IF v_doc.unlocked_at IS NOT NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen sedang dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    IF v_doc.type = 'quote' THEN
        IF v_doc.status = 'Terkirim' AND p_to IN ('Disetujui', 'Ditolak', 'Kedaluwarsa') THEN
            v_allowed := true;
        END IF;
    ELSIF v_doc.type = 'invoice' THEN
        IF v_doc.status = 'Terkirim' AND p_to = 'Menunggu Cair' THEN
            v_allowed := true;
        ELSIF v_doc.status IN ('Terkirim', 'Menunggu Cair') AND p_to = 'Dibatalkan' THEN
            SELECT COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN amount ELSE -amount END), 0)
              INTO v_net
              FROM public.payments
              WHERE invoice_id = p_document_id;

            IF v_net = 0 THEN
                v_allowed := true;
            END IF;
        END IF;
    ELSIF v_doc.type = 'receipt' THEN
        IF v_doc.status = 'Terbit' AND p_to = 'Dibatalkan' THEN
            v_allowed := true;
        END IF;
    END IF;

    IF NOT v_allowed THEN
        RAISE EXCEPTION 'INVALID_TRANSITION: % -> % tidak sah', v_doc.status, p_to USING ERRCODE = 'VD002';
    END IF;

    PERFORM public.fn_document_add_grant(
        p_document_id,
        'transisi',
        p_actor,
        p_reason,
        jsonb_build_object('from', v_doc.status, 'to', p_to)
    );

    UPDATE public.documents
       SET status = p_to,
           version = v_doc.version + 1,
           updated_at = clock_timestamp()
     WHERE id = p_document_id;

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        p_actor,
        'status_changed',
        jsonb_build_object('from', v_doc.status, 'to', p_to, 'reason', p_reason),
        'document',
        p_document_id,
        now()
    );
END
$$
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
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_begin_edit(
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

    IF v_doc.unlocked_at IS NULL THEN
        RAISE EXCEPTION 'DOCUMENT_LOCKED: dokumen belum dibuka kuncinya' USING ERRCODE = 'VD001';
    END IF;

    PERFORM public.fn_document_add_grant(p_document_id, 'sunting', p_actor, p_reason, NULL);

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        p_actor,
        'edit_started',
        jsonb_build_object('reason', p_reason),
        'document',
        p_document_id,
        now()
    );
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_document_prune_edit_grants()
RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_count integer;
BEGIN
    DELETE FROM public.document_edit_grants WHERE created_at < now() - interval '1 day';
    GET DIAGNOSTICS v_count = ROW_COUNT;
    RETURN v_count;
END
$$
SQL);

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.fn_payment_reverse(
    p_payment_id bigint,
    p_actor text,
    p_reason text
)
RETURNS bigint
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_orig public.payments%ROWTYPE;
    v_reversal_id bigint;
    v_invoice_status text;
BEGIN
    IF p_actor IS NULL OR btrim(p_actor) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: aktor wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    IF p_reason IS NULL OR btrim(p_reason) = '' THEN
        RAISE EXCEPTION 'VALIDATION_FAILED: alasan wajib diisi' USING ERRCODE = 'VD004';
    END IF;

    SELECT * INTO v_orig FROM public.payments WHERE id = p_payment_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: pembayaran tidak ditemukan' USING ERRCODE = 'VD003';
    END IF;

    IF v_orig.reversal_of_id IS NOT NULL THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: pembalik tidak dapat dibalik' USING ERRCODE = 'VD003';
    END IF;

    IF EXISTS (SELECT 1 FROM public.payments WHERE reversal_of_id = p_payment_id) THEN
        RAISE EXCEPTION 'PAYMENT_REJECTED: pembayaran sudah dibalik' USING ERRCODE = 'VD003';
    END IF;

    IF v_orig.invoice_id IS NOT NULL THEN
        SELECT status INTO v_invoice_status FROM public.documents WHERE id = v_orig.invoice_id FOR UPDATE;
        IF v_invoice_status = 'Dibatalkan' THEN
            RAISE EXCEPTION 'PAYMENT_REJECTED: invoice dibatalkan tidak menerima pembalik' USING ERRCODE = 'VD003';
        END IF;
    END IF;

    PERFORM public.fn_document_add_grant(
        v_orig.invoice_id,
        'pembayaran',
        p_actor,
        'pembalik pembayaran',
        jsonb_build_object('payment_id', p_payment_id)
    );

    INSERT INTO public.payments (
        invoice_id,
        reversal_of_id,
        paid_on,
        amount,
        method,
        category,
        notes,
        is_overpayment,
        created_at,
        updated_at
    )
    VALUES (
        v_orig.invoice_id,
        p_payment_id,
        (now() AT TIME ZONE 'Asia/Jakarta')::date,
        v_orig.amount,
        v_orig.method,
        v_orig.category,
        p_reason,
        false,
        now(),
        now()
    )
    RETURNING id INTO v_reversal_id;

    INSERT INTO public.audit_logs (actor, action, changes, entry_type, entry_id, created_at)
    VALUES (
        p_actor,
        'payment_reversed',
        jsonb_build_object(
            'payment_id', p_payment_id,
            'reversal_id', v_reversal_id,
            'invoice_id', v_orig.invoice_id,
            'amount', v_orig.amount,
            'reason', p_reason
        ),
        'payment',
        p_payment_id,
        now()
    );

    RETURN v_reversal_id;
END
$$
SQL);

        DB::statement('CREATE TRIGGER documents_guard BEFORE UPDATE OR DELETE ON public.documents FOR EACH ROW EXECUTE FUNCTION public.documents_guard()');
        DB::statement('ALTER TABLE public.documents ENABLE ALWAYS TRIGGER documents_guard');

        DB::statement('CREATE TRIGGER document_items_guard BEFORE INSERT OR UPDATE OR DELETE ON public.document_items FOR EACH ROW EXECUTE FUNCTION public.document_items_guard()');
        DB::statement('ALTER TABLE public.document_items ENABLE ALWAYS TRIGGER document_items_guard');

        DB::statement('CREATE TRIGGER document_snapshots_guard BEFORE INSERT OR UPDATE OR DELETE ON public.document_snapshots FOR EACH ROW EXECUTE FUNCTION public.document_snapshots_guard()');
        DB::statement('ALTER TABLE public.document_snapshots ENABLE ALWAYS TRIGGER document_snapshots_guard');

        DB::statement('CREATE TRIGGER payments_guard BEFORE INSERT OR UPDATE OR DELETE ON public.payments FOR EACH ROW EXECUTE FUNCTION public.payments_guard()');
        DB::statement('ALTER TABLE public.payments ENABLE ALWAYS TRIGGER payments_guard');

        DB::statement('CREATE TRIGGER payments_after_insert AFTER INSERT ON public.payments FOR EACH ROW EXECUTE FUNCTION public.payments_after_insert()');
        DB::statement('ALTER TABLE public.payments ENABLE ALWAYS TRIGGER payments_after_insert');

        foreach ([
            'public.fn_document_has_grant(bigint, text)',
            'public.fn_document_add_grant(bigint, text, text, text, jsonb)',
            'public.documents_guard()',
            'public.fn_document_items_allowed(bigint)',
            'public.document_items_guard()',
            'public.document_snapshots_guard()',
            'public.payments_guard()',
            'public.payments_after_insert()',
            'public.fn_document_relock(bigint, jsonb, text, text)',
            'public.fn_document_prune_edit_grants()',
            'public.fn_document_allocate_number(bigint, text)',
            'public.fn_document_finalize(bigint, text, jsonb, text, text)',
            'public.fn_document_transition(bigint, text, text, text)',
            'public.fn_document_unlock(bigint, text, text)',
            'public.fn_document_begin_edit(bigint, text, text)',
            'public.fn_payment_reverse(bigint, text, text)',
        ] as $signature) {
            DB::statement("REVOKE ALL ON FUNCTION {$signature} FROM PUBLIC");
        }

        DB::statement('REVOKE ALL ON TABLE public.document_edit_grants FROM PUBLIC');
        DB::statement('REVOKE ALL ON SEQUENCE public.document_edit_grants_id_seq FROM PUBLIC');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE public.document_edit_grants FROM vesa_app;
        REVOKE ALL ON SEQUENCE public.document_edit_grants_id_seq FROM vesa_app;

        REVOKE ALL ON TABLE public.document_snapshots FROM vesa_app;
        GRANT SELECT ON TABLE public.document_snapshots TO vesa_app;

        REVOKE ALL ON TABLE public.document_counters FROM vesa_app;
        GRANT SELECT ON TABLE public.document_counters TO vesa_app;

        REVOKE ALL ON TABLE public.payments FROM vesa_app;
        GRANT SELECT, INSERT ON TABLE public.payments TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE public.payments_id_seq TO vesa_app;

        REVOKE ALL ON TABLE public.documents FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.documents TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE public.documents_id_seq TO vesa_app;

        REVOKE ALL ON TABLE public.document_items FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.document_items TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE public.document_items_id_seq TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_has_grant(bigint, text) FROM vesa_app;
        REVOKE ALL ON FUNCTION public.fn_document_add_grant(bigint, text, text, text, jsonb) FROM vesa_app;
        REVOKE ALL ON FUNCTION public.documents_guard() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.fn_document_items_allowed(bigint) FROM vesa_app;
        REVOKE ALL ON FUNCTION public.document_items_guard() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.document_snapshots_guard() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.payments_guard() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.payments_after_insert() FROM vesa_app;
        REVOKE ALL ON FUNCTION public.fn_document_relock(bigint, jsonb, text, text) FROM vesa_app;
        REVOKE ALL ON FUNCTION public.fn_document_prune_edit_grants() FROM vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_allocate_number(bigint, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_allocate_number(bigint, text) TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_finalize(bigint, text, jsonb, text, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_finalize(bigint, text, jsonb, text, text) TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_transition(bigint, text, text, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_transition(bigint, text, text, text) TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_unlock(bigint, text, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_unlock(bigint, text, text) TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_document_begin_edit(bigint, text, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_begin_edit(bigint, text, text) TO vesa_app;

        REVOKE ALL ON FUNCTION public.fn_payment_reverse(bigint, text, text) FROM vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_payment_reverse(bigint, text, text) TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS documents_guard ON public.documents');
        DB::statement('DROP TRIGGER IF EXISTS document_items_guard ON public.document_items');
        DB::statement('DROP TRIGGER IF EXISTS document_snapshots_guard ON public.document_snapshots');
        DB::statement('DROP TRIGGER IF EXISTS payments_guard ON public.payments');
        DB::statement('DROP TRIGGER IF EXISTS payments_after_insert ON public.payments');

        foreach ([
            'public.fn_payment_reverse(bigint, text, text)',
            'public.fn_document_prune_edit_grants()',
            'public.fn_document_begin_edit(bigint, text, text)',
            'public.fn_document_unlock(bigint, text, text)',
            'public.fn_document_transition(bigint, text, text, text)',
            'public.fn_document_finalize(bigint, text, jsonb, text, text)',
            'public.fn_document_relock(bigint, jsonb, text, text)',
            'public.fn_document_allocate_number(bigint, text)',
            'public.payments_after_insert()',
            'public.payments_guard()',
            'public.document_snapshots_guard()',
            'public.document_items_guard()',
            'public.fn_document_items_allowed(bigint)',
            'public.documents_guard()',
            'public.fn_document_add_grant(bigint, text, text, text, jsonb)',
            'public.fn_document_has_grant(bigint, text)',
        ] as $signature) {
            DB::statement("DROP FUNCTION IF EXISTS {$signature}");
        }

        DB::statement('DROP TABLE IF EXISTS public.document_edit_grants');

        DB::statement('ALTER TABLE public.documents ALTER COLUMN updated_at TYPE timestamptz(0)');
    }
};

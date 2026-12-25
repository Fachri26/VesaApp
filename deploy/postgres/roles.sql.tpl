-- VesaApp PostgreSQL roles, database, and least-privilege grants.
-- Jalankan sebagai superuser PostgreSQL (mis. `runuser -u postgres -- env ... psql -f`).
-- Variabel lingkungan wajib: VESA_DB_NAME, VESA_DB_MIGRATOR_PASSWORD, VESA_DB_APP_PASSWORD.
-- Jangan pernah menaruh password asli di repositori atau log skrip.

\set ON_ERROR_STOP on
\getenv vesa_db_name VESA_DB_NAME
\getenv vesa_migrator_password VESA_DB_MIGRATOR_PASSWORD
\getenv vesa_app_password VESA_DB_APP_PASSWORD

SELECT format(
    'CREATE ROLE vesa_migrator LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT',
    :'vesa_migrator_password'
)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_migrator')
\gexec

ALTER ROLE vesa_migrator WITH LOGIN PASSWORD :'vesa_migrator_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;

SELECT format(
    'CREATE ROLE vesa_app LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT',
    :'vesa_app_password'
)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app')
\gexec

ALTER ROLE vesa_app WITH LOGIN PASSWORD :'vesa_app_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;

SELECT format(
    'CREATE DATABASE %I OWNER vesa_migrator ENCODING ''UTF8''',
    :'vesa_db_name'
)
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'vesa_db_name')
\gexec

ALTER DATABASE :"vesa_db_name" OWNER TO vesa_migrator;

\connect :"vesa_db_name"

REVOKE ALL ON DATABASE :"vesa_db_name" FROM PUBLIC;
REVOKE CREATE, TEMPORARY ON DATABASE :"vesa_db_name" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"vesa_db_name" TO vesa_app;
GRANT ALL ON DATABASE :"vesa_db_name" TO vesa_migrator;

REVOKE ALL ON SCHEMA public FROM PUBLIC;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
REVOKE CREATE ON SCHEMA public FROM vesa_app;
GRANT USAGE ON SCHEMA public TO vesa_app;
GRANT ALL ON SCHEMA public TO vesa_migrator;

-- vesa_app tidak pernah memiliki hak DDL atau default privilege apa pun.
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON TABLES FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON TABLES FROM vesa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM vesa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON FUNCTIONS FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE vesa_migrator IN SCHEMA public
    REVOKE ALL ON FUNCTIONS FROM vesa_app;

REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM vesa_app;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM vesa_app;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM vesa_app;

DO $$
DECLARE
    table_name text;
    dml_tables text[] := ARRAY[
        'users',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'telegram_users',
        'prayer_times',
        'settings',
        'clients',
        'contacts',
        'client_contact',
        'contact_aliases',
        'schedules',
        'pengingat_log',
        'pesan_masuk',
        'parse_results',
        'conflict_cases',
        'pending_confirmations',
        'unregistered_sender_logs',
        'outbound_messages'
    ];
BEGIN
    FOREACH table_name IN ARRAY dml_tables LOOP
        IF to_regclass(format('public.%I', table_name)) IS NOT NULL THEN
            EXECUTE format(
                'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.%I TO vesa_app',
                table_name
            );

            IF to_regclass(format('public.%I_id_seq', table_name)) IS NOT NULL THEN
                EXECUTE format(
                    'GRANT USAGE, SELECT ON SEQUENCE public.%I_id_seq TO vesa_app',
                    table_name
                );
            END IF;
        END IF;
    END LOOP;

    -- Audit dan versi entri bersifat append-only bagi peran aplikasi.
    IF to_regclass('public.audit_logs') IS NOT NULL THEN
        GRANT SELECT, INSERT ON TABLE public.audit_logs TO vesa_app;
        IF to_regclass('public.audit_logs_id_seq') IS NOT NULL THEN
            GRANT USAGE, SELECT ON SEQUENCE public.audit_logs_id_seq TO vesa_app;
        END IF;
    END IF;

    IF to_regclass('public.entry_versions') IS NOT NULL THEN
        GRANT SELECT, INSERT ON TABLE public.entry_versions TO vesa_app;
        IF to_regclass('public.entry_versions_id_seq') IS NOT NULL THEN
            GRANT USAGE, SELECT ON SEQUENCE public.entry_versions_id_seq TO vesa_app;
        END IF;
    END IF;

    -- Tabel dokumen dan pembayaran disiapkan untuk T-040/T-041.
    IF to_regclass('public.document_edit_grants') IS NOT NULL THEN
        REVOKE ALL ON TABLE public.document_edit_grants FROM PUBLIC, vesa_app;
    END IF;

    IF to_regclass('public.document_snapshots') IS NOT NULL THEN
        REVOKE ALL ON TABLE public.document_snapshots FROM PUBLIC, vesa_app;
        GRANT SELECT ON TABLE public.document_snapshots TO vesa_app;
    END IF;

    IF to_regclass('public.document_counters') IS NOT NULL THEN
        REVOKE ALL ON TABLE public.document_counters FROM PUBLIC, vesa_app;
        GRANT SELECT ON TABLE public.document_counters TO vesa_app;
    END IF;

    IF to_regclass('public.payments') IS NOT NULL THEN
        REVOKE ALL ON TABLE public.payments FROM PUBLIC, vesa_app;
        GRANT SELECT, INSERT ON TABLE public.payments TO vesa_app;
        IF to_regclass('public.payments_id_seq') IS NOT NULL THEN
            GRANT USAGE, SELECT ON SEQUENCE public.payments_id_seq TO vesa_app;
        END IF;
    END IF;

    FOREACH table_name IN ARRAY ARRAY['documents', 'document_items'] LOOP
        IF to_regclass(format('public.%I', table_name)) IS NOT NULL THEN
            EXECUTE format(
                'REVOKE ALL ON TABLE public.%I FROM PUBLIC, vesa_app',
                table_name
            );
            EXECUTE format(
                'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.%I TO vesa_app',
                table_name
            );
            IF to_regclass(format('public.%I_id_seq', table_name)) IS NOT NULL THEN
                EXECUTE format(
                    'GRANT USAGE, SELECT ON SEQUENCE public.%I_id_seq TO vesa_app',
                    table_name
                );
            END IF;
        END IF;
    END LOOP;

    -- Hanya fungsi bernama yang dipanggil aplikasi yang boleh dieksekusi vesa_app.
    IF to_regprocedure('public.fn_document_allocate_number(bigint, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_allocate_number(bigint, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_allocate_number(bigint, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_document_finalize(bigint, text, jsonb, text, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_finalize(bigint, text, jsonb, text, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_finalize(bigint, text, jsonb, text, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_document_transition(bigint, text, text, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_transition(bigint, text, text, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_transition(bigint, text, text, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_document_unlock(bigint, text, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_unlock(bigint, text, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_unlock(bigint, text, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_document_begin_edit(bigint, text, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_begin_edit(bigint, text, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_document_begin_edit(bigint, text, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_payment_reverse(bigint, text, text)') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_payment_reverse(bigint, text, text) FROM PUBLIC, vesa_app;
        GRANT EXECUTE ON FUNCTION public.fn_payment_reverse(bigint, text, text) TO vesa_app;
    END IF;

    IF to_regprocedure('public.fn_document_prune_edit_grants()') IS NOT NULL THEN
        REVOKE ALL ON FUNCTION public.fn_document_prune_edit_grants() FROM PUBLIC, vesa_app;
    END IF;
END
$$;

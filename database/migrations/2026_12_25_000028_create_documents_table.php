<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->text('number')->nullable()->unique();
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->nullOnDelete();
            $table->foreignId('source_quote_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->text('subject')->nullable();
            $table->text('job_location')->nullable();
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->bigInteger('discount')->default(0);
            $table->decimal('tax_percent', 8, 4)->default(0);
            $table->bigInteger('total')->default(0);
            $table->string('status', 32)->default('Draft');
            $table->integer('version')->default(1);
            $table->date('work_completed_on')->nullable();
            $table->date('valid_until')->nullable();
            $table->text('estimated_days')->nullable();
            $table->text('payment_terms')->nullable();
            $table->text('warranty')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('unlocked_at')->nullable();
            $table->text('unlocked_by')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('client_id');
            $table->index(['type', 'status']);
            $table->index('schedule_id');
            $table->index('source_quote_id');
            $table->index('issued_on');
        });

        // Numeric tanpa skala: literal 100.5 harus ditolak, bukan dibulatkan diam-diam.
        DB::statement('ALTER TABLE documents ALTER COLUMN discount TYPE numeric USING discount::numeric');
        DB::statement('ALTER TABLE documents ALTER COLUMN discount SET DEFAULT 0');
        DB::statement('ALTER TABLE documents ALTER COLUMN total TYPE numeric USING total::numeric');
        DB::statement('ALTER TABLE documents ALTER COLUMN total SET DEFAULT 0');

        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_type_check CHECK (type IN ('invoice', 'quote', 'receipt'))");
        DB::statement(<<<'SQL'
ALTER TABLE documents ADD CONSTRAINT documents_status_check CHECK (
    (type = 'quote' AND status IN ('Draft', 'Terkirim', 'Disetujui', 'Ditolak', 'Kedaluwarsa'))
    OR (type = 'invoice' AND status IN ('Draft', 'Terkirim', 'Menunggu Cair', 'Dibayar sebagian', 'Lunas', 'Dibatalkan'))
    OR (type = 'receipt' AND status IN ('Draft', 'Terbit', 'Dibatalkan'))
)
SQL);
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_number_status_check CHECK ((number IS NULL) = (status = 'Draft'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_due_on_invoice_check CHECK (type <> 'invoice' OR due_on IS NOT NULL)");
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_discount_check CHECK (discount = trunc(discount) AND discount >= 0 AND discount <= 9223372036854775807)');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_tax_percent_check CHECK (tax_percent >= 0)');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_total_check CHECK (total = trunc(total) AND total >= 0 AND total <= 9223372036854775807)');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_version_check CHECK (version >= 1)');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_source_quote_check CHECK (source_quote_id IS NULL OR (type = \'invoice\' AND source_quote_id <> id))');

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION documents_source_quote_type_guard() RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF NEW.source_quote_id IS NOT NULL THEN
        IF NOT EXISTS (
            SELECT 1 FROM documents WHERE id = NEW.source_quote_id AND type = 'quote'
        ) THEN
            RAISE EXCEPTION 'source_quote_id harus menunjuk dokumen quote'
                USING ERRCODE = '23514';
        END IF;
    END IF;

    RETURN NEW;
END
$$
SQL);
        DB::statement('CREATE TRIGGER documents_source_quote_type_guard BEFORE INSERT OR UPDATE OF source_quote_id ON documents FOR EACH ROW EXECUTE FUNCTION documents_source_quote_type_guard()');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE documents TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE documents_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
        DB::statement('DROP FUNCTION IF EXISTS documents_source_quote_type_guard()');
    }
};

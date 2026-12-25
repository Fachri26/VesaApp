<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->foreignId('category_id')->constrained('expense_categories');
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->nullOnDelete();
            // FK ke document_items dipasang oleh migrasi T-040 saat tabel itu dibuat.
            $table->unsignedBigInteger('document_item_id')->nullable();
            $table->bigInteger('amount');
            $table->date('spent_on');
            $table->text('item_name')->nullable();
            $table->text('supplier')->nullable();
            $table->text('notes')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('status', 32)->default('sudah_dibayar');
            $table->integer('version')->default(1);
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('spent_on');
            $table->index('paid_on');
            $table->index('category_id');
            $table->index('client_id');
            $table->index('schedule_id');
            $table->index('document_item_id');
            $table->index(['amount', 'spent_on']);
        });

        // Numeric tanpa skala: PostgreSQL tidak membulatkan diam-diam 100.5 menjadi 101.
        DB::statement('ALTER TABLE expenses ALTER COLUMN amount TYPE numeric USING amount::numeric');
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_check CHECK (amount = trunc(amount) AND amount > 0 AND amount <= 9223372036854775807)');
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_status_check CHECK (status IN ('sudah_dibayar', 'belum_dibayar'))");
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_paid_on_status_check CHECK ((status = 'belum_dibayar') = (paid_on IS NULL))");
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_version_check CHECK (version >= 1)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE expenses TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE expenses_id_seq TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE expense_code_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kwitansi langsung boleh tanpa klien (hanya nama penerima bebas).
        DB::statement('ALTER TABLE public.documents ALTER COLUMN client_id DROP NOT NULL');

        Schema::create('receipt_details', function (Blueprint $table) {
            $table->foreignId('document_id')->primary()->constrained('documents')->cascadeOnDelete();
            $table->text('payer_name')->nullable();
            $table->string('category', 32)->nullable();
            $table->text('method')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE public.receipt_details ADD CONSTRAINT receipt_details_category_check CHECK (category IS NULL OR category IN ('penjualan_langsung', 'servis_langsung'))");

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.receipt_details TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_details');
        DB::statement('ALTER TABLE public.documents ALTER COLUMN client_id SET NOT NULL');
    }
};

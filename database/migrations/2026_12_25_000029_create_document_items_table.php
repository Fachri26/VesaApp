<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->string('type', 16);
            $table->text('description');
            $table->decimal('qty', 12, 3);
            $table->text('unit')->nullable();
            $table->bigInteger('unit_price');
            $table->integer('position')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('document_id');
        });

        DB::statement('ALTER TABLE document_items ALTER COLUMN unit_price TYPE numeric USING unit_price::numeric');

        DB::statement("ALTER TABLE document_items ADD CONSTRAINT document_items_type_check CHECK (type IN ('jasa', 'sparepart', 'paket', 'material'))");
        DB::statement('ALTER TABLE document_items ADD CONSTRAINT document_items_qty_check CHECK (qty > 0)');
        DB::statement('ALTER TABLE document_items ADD CONSTRAINT document_items_unit_price_check CHECK (unit_price = trunc(unit_price) AND unit_price >= 0 AND unit_price <= 9223372036854775807)');

        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_document_item_id_foreign FOREIGN KEY (document_item_id) REFERENCES document_items (id) ON DELETE SET NULL');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE document_items TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE document_items_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_document_item_id_foreign');
        Schema::dropIfExists('document_items');
    }
};

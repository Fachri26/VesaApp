<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->nullable()->constrained('documents');
            $table->foreignId('reversal_of_id')->nullable()->constrained('payments');
            $table->date('paid_on');
            $table->bigInteger('amount');
            $table->text('method');
            $table->string('category', 32)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_overpayment')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('invoice_id');
            $table->index('paid_on');
        });

        DB::statement('ALTER TABLE payments ALTER COLUMN amount TYPE numeric USING amount::numeric');

        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_category_check CHECK (category IS NULL OR category IN ('penjualan_langsung', 'servis_langsung'))");
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_category_invoice_check CHECK ((invoice_id IS NULL) = (category IS NOT NULL))');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_check CHECK (amount = trunc(amount) AND amount > 0 AND amount <= 9223372036854775807)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_reversal_self_check CHECK (reversal_of_id IS NULL OR reversal_of_id <> id)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_method_not_blank_check CHECK (btrim(method) <> '')");
        DB::statement('CREATE UNIQUE INDEX payments_reversal_of_unique ON payments (reversal_of_id) WHERE reversal_of_id IS NOT NULL');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE payments TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE payments_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};

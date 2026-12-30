<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_status_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->string('status', 32);
            $table->bigInteger('approved_amount')->nullable();
            $table->string('channel', 32)->nullable();
            $table->text('actor');
            $table->timestampTz('created_at')->useCurrent();

            $table->index('unit_id');
            $table->index('created_at');
        });

        DB::statement(<<<'SQL'
ALTER TABLE unit_status_logs ADD CONSTRAINT unit_status_logs_status_check CHECK (status IN ('diterima', 'diagnosa', 'menunggu_persetujuan', 'dikerjakan', 'selesai', 'diambil'))
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE unit_status_logs ADD CONSTRAINT unit_status_logs_approved_amount_check CHECK (approved_amount IS NULL OR (approved_amount >= 0 AND approved_amount = trunc(approved_amount::numeric)))
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE unit_status_logs ADD CONSTRAINT unit_status_logs_channel_check CHECK (channel IS NULL OR channel IN ('telegram', 'whatsapp', 'tatap_muka', 'telepon', 'lainnya'))
SQL);

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE unit_status_logs FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE unit_status_logs TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE unit_status_logs_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_status_logs');
    }
};

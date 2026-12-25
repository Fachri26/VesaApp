<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengingat_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->date('date');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
        });

        DB::statement("ALTER TABLE pengingat_log ADD CONSTRAINT pengingat_log_kind_check CHECK (kind IN ('pagi', 'susulan_30'))");
        DB::statement(<<<'SQL'
ALTER TABLE pengingat_log
ADD CONSTRAINT pengingat_log_kind_schedule_check
CHECK (
    (kind = 'pagi' AND schedule_id IS NULL)
    OR (kind <> 'pagi' AND schedule_id IS NOT NULL)
)
SQL);
        DB::statement('CREATE UNIQUE INDEX pengingat_log_schedule_kind_date_unique ON pengingat_log (schedule_id, kind, date) NULLS NOT DISTINCT');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE pengingat_log TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE pengingat_log_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('pengingat_log');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE schedule_code_seq START WITH 1 INCREMENT BY 1');

        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->foreignId('client_id')->constrained('clients');
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('job_type', 32);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('window_end')->nullable();
            $table->integer('duration_min')->default(60);
            $table->boolean('time_exact')->default(true);
            $table->text('location')->nullable();
            $table->text('problem')->nullable();
            $table->string('status', 32)->default('terjadwal');
            $table->date('completed_on')->nullable();
            $table->integer('version')->default(1);
            $table->timestampTz('deleted_at')->nullable();
            $table->boolean('reminder_enabled')->default(true);

            $table->index('starts_at');
            $table->index('client_id');
        });

        DB::statement('ALTER SEQUENCE schedule_code_seq OWNED BY schedules.id');
        DB::statement("ALTER TABLE schedules ADD CONSTRAINT schedules_job_type_check CHECK (job_type IN ('laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'))");
        DB::statement("ALTER TABLE schedules ADD CONSTRAINT schedules_status_check CHECK (status IN ('terjadwal', 'tentatif', 'menunggu_konfirmasi', 'selesai', 'dibatalkan', 'belum_sepakat'))");
        DB::statement('ALTER TABLE schedules ADD CONSTRAINT schedules_duration_min_check CHECK (duration_min > 0)');
        DB::statement('ALTER TABLE schedules ADD CONSTRAINT schedules_version_check CHECK (version >= 1)');
        DB::statement("ALTER TABLE schedules ADD CONSTRAINT schedules_starts_at_status_check CHECK (status = 'belum_sepakat' OR starts_at IS NOT NULL)");

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE schedules TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE schedules_id_seq TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE schedule_code_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('schedules');
        DB::statement('DROP SEQUENCE IF EXISTS schedule_code_seq');
    }
};

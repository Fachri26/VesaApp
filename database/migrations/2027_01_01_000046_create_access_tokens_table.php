<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('unit_id')->nullable()->constrained('units')->cascadeOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('schedules')->cascadeOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('last_accessed_at')->nullable();
            $table->index('unit_id');
            $table->index('schedule_id');
            $table->index('expires_at');
        });

        DB::statement('ALTER TABLE access_tokens ADD CONSTRAINT access_tokens_subject_check CHECK (num_nonnulls(unit_id, schedule_id) = 1)');
        DB::statement('REVOKE ALL ON TABLE access_tokens FROM PUBLIC');
        DB::statement('REVOKE ALL ON SEQUENCE access_tokens_id_seq FROM PUBLIC');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE access_tokens FROM vesa_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access_tokens TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE access_tokens_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('access_tokens');
    }
};

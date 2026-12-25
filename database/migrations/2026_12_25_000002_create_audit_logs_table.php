<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('actor');
            $table->string('action');
            $table->jsonb('changes')->default('{}');
            $table->string('entry_type')->nullable();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['entry_type', 'entry_id']);
            $table->index('created_at');
        });

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        REVOKE ALL ON TABLE audit_logs FROM vesa_app;
        GRANT SELECT, INSERT ON TABLE audit_logs TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE audit_logs_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};

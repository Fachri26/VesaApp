<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unregistered_sender_logs', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('telegram_id');
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('expires_at')->default(DB::raw("now() + interval '30 days'"));

            $table->index('expires_at');
        });

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE unregistered_sender_logs TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE unregistered_sender_logs_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('unregistered_sender_logs');
    }
};

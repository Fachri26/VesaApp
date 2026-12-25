<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_messages', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key')->unique();
            $table->bigInteger('telegram_id')->nullable();
            $table->bigInteger('chat_id');
            $table->string('kind', 20);
            $table->jsonb('payload')->default('{}');
            $table->string('status', 20)->default('menunggu');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['status', 'available_at']);
        });

        DB::statement("ALTER TABLE outbound_messages ADD CONSTRAINT outbound_messages_kind_check CHECK (kind IN ('teks', 'tombol', 'edit', 'answer_callback'))");
        DB::statement("ALTER TABLE outbound_messages ADD CONSTRAINT outbound_messages_status_check CHECK (status IN ('menunggu', 'terkirim', 'gagal'))");
        DB::statement('ALTER TABLE outbound_messages ADD CONSTRAINT outbound_messages_attempts_check CHECK (attempts >= 0)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE outbound_messages TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE outbound_messages_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_messages');
    }
};

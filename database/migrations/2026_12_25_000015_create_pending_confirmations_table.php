<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_confirmations', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('telegram_id');
            $table->bigInteger('chat_id');
            $table->bigInteger('bot_message_id');
            $table->foreignId('pesan_masuk_id')->constrained('pesan_masuk')->cascadeOnDelete();
            $table->foreignId('parse_result_id')->constrained('parse_results')->cascadeOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->string('state', 20)->default('menunggu');
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('closed_at')->nullable();

            $table->index(['telegram_id', 'state']);
            $table->index('expires_at');
        });

        DB::statement("ALTER TABLE pending_confirmations ADD CONSTRAINT pending_confirmations_state_check CHECK (state IN ('menunggu', 'dijawab', 'kedaluwarsa', 'dipindahkan', 'ditolak'))");
        DB::statement("CREATE UNIQUE INDEX pending_confirmations_one_waiting_per_telegram ON pending_confirmations (telegram_id) WHERE state = 'menunggu'");

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE pending_confirmations TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE pending_confirmations_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_confirmations');
    }
};

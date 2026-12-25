<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pesan_masuk', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('update_id')->unique();
            $table->string('update_type', 20)->default('message');
            $table->bigInteger('telegram_id');
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->bigInteger('reply_to_message_id')->nullable();
            $table->text('callback_data')->nullable();
            $table->text('raw_text')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->string('status', 20)->default('menunggu');
            $table->timestampTz('lease_until')->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('available_at')->useCurrent();
            $table->text('last_error')->nullable();
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();

            $table->index(['status', 'available_at']);
        });

        DB::statement("ALTER TABLE pesan_masuk ADD CONSTRAINT pesan_masuk_update_type_check CHECK (update_type IN ('message', 'callback_query', 'other'))");
        DB::statement("ALTER TABLE pesan_masuk ADD CONSTRAINT pesan_masuk_status_check CHECK (status IN ('menunggu', 'diproses', 'selesai', 'gagal', 'dilewati'))");
        DB::statement('ALTER TABLE pesan_masuk ADD CONSTRAINT pesan_masuk_attempts_check CHECK (attempts >= 0)');
        DB::statement('ALTER TABLE pesan_masuk ADD CONSTRAINT pesan_masuk_callback_data_length_check CHECK (callback_data IS NULL OR octet_length(callback_data) <= 64)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE pesan_masuk TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE pesan_masuk_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('pesan_masuk');
    }
};

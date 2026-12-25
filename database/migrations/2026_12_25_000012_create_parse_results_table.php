<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parse_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('pesan_masuk')->cascadeOnDelete();
            $table->jsonb('result');
            $table->text('masked_text')->nullable();
            $table->decimal('confidence', 4, 3);
            $table->timestampTz('created_at')->useCurrent();

            $table->index('message_id');
        });

        DB::statement('ALTER TABLE parse_results ADD CONSTRAINT parse_results_confidence_check CHECK (confidence >= 0 AND confidence <= 1)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE parse_results TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE parse_results_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('parse_results');
    }
};

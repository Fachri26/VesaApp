<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_counters', function (Blueprint $table) {
            $table->string('type', 16);
            $table->integer('year');
            $table->integer('last_number')->default(0);

            $table->primary(['type', 'year']);
        });

        DB::statement("ALTER TABLE document_counters ADD CONSTRAINT document_counters_type_check CHECK (type IN ('invoice', 'quote', 'receipt'))");
        DB::statement('ALTER TABLE document_counters ADD CONSTRAINT document_counters_last_number_check CHECK (last_number >= 0)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE document_counters TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_counters');
    }
};

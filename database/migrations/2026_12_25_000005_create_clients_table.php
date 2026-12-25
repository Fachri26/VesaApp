<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('name');
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->integer('default_due_days')->nullable()->default(7);
            $table->foreignId('merged_into_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->timestampTz('archived_at')->nullable();

            $table->index('name');
        });

        DB::statement("ALTER TABLE clients ADD CONSTRAINT clients_type_check CHECK (type IN ('perorangan', 'instansi'))");
        DB::statement('ALTER TABLE clients ADD CONSTRAINT clients_default_due_days_check CHECK (default_due_days IS NULL OR default_due_days >= 0)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE clients TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE clients_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};

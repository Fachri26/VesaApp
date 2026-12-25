<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('CREATE UNIQUE INDEX expense_categories_name_lower_unique ON expense_categories (LOWER(name))');
        DB::statement('ALTER TABLE expense_categories ADD CONSTRAINT expense_categories_name_check CHECK (name = btrim(name) AND char_length(name) > 0)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE expense_categories TO vesa_app;
        GRANT USAGE, SELECT ON SEQUENCE expense_categories_id_seq TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_categories');
    }
};

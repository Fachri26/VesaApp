<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_profile', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            $table->string('name');
            $table->text('address')->nullable();
            $table->text('bank_account')->nullable();
            $table->text('logo_path')->nullable();
            $table->text('stamp_path')->nullable();
            $table->text('signature_path')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->text('default_payment_terms')->nullable();
            $table->text('default_warranty')->nullable();
            $table->text('default_notes')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement('ALTER TABLE business_profile ADD CONSTRAINT business_profile_singleton_check CHECK (id = 1)');

        DB::statement(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'vesa_app') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE business_profile TO vesa_app;
    END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('business_profile');
    }
};

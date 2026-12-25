<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.conflict_cases ALTER COLUMN entry_id DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DELETE FROM public.conflict_cases WHERE entry_id IS NULL');
        DB::statement('ALTER TABLE public.conflict_cases ALTER COLUMN entry_id SET NOT NULL');
    }
};

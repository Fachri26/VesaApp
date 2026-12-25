<?php

namespace Database\Seeders;

use App\Enums\ExpenseCategorySeed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now('UTC');

        $rows = array_map(
            static fn (string $name): array => [
                'name' => $name,
                'created_at' => $now,
            ],
            ExpenseCategorySeed::names(),
        );

        DB::table('expense_categories')->insertOrIgnore($rows);
    }
}

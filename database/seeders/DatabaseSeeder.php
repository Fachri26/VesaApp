<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SettingsSeeder::class);
        $this->call(ExpenseCategorySeeder::class);
        $this->call(BusinessProfileSeeder::class);
    }
}

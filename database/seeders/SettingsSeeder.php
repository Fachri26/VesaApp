<?php

namespace Database\Seeders;

use App\Services\Settings\SettingsRepository;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        app(SettingsRepository::class)->seedDefaults();
    }
}

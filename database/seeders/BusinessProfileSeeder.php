<?php

namespace Database\Seeders;

use App\Models\BusinessProfile;
use App\Services\Business\BusinessProfileService;
use Illuminate\Database\Seeder;

class BusinessProfileSeeder extends Seeder
{
    public function run(): void
    {
        BusinessProfile::query()->firstOrCreate(
            ['id' => 1],
            BusinessProfileService::defaults(),
        );
    }
}

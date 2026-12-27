<?php

namespace Database\Seeders;

use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AcceptanceFixtureSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            SettingsSeeder::class,
            ExpenseCategorySeeder::class,
            BusinessProfileSeeder::class,
        ]);

        foreach ([
            ['name' => 'Bu Contoh', 'type' => 'perorangan'],
            ['name' => 'Pak Andi', 'type' => 'perorangan'],
            ['name' => 'CV Maju', 'type' => 'instansi'],
            ['name' => 'Pak Budi', 'type' => 'perorangan'],
            ['name' => 'Bu Sari', 'type' => 'perorangan'],
            ['name' => 'Klinik Sehat', 'type' => 'instansi'],
        ] as $client) {
            DB::table('clients')->insertOrIgnore([
                'type' => $client['type'],
                'name' => $client['name'],
                'address' => 'Jl. Melati No. 7',
                'default_due_days' => 7,
            ]);
        }

        DB::table('settings')->updateOrInsert(
            ['key' => 'parser.technician_names'],
            ['value' => json_encode(['Teknisi'], JSON_THROW_ON_ERROR)],
        );

        $fixturePath = base_path('tests/Fixtures/prayer/jakarta_2026_2027.json');

        if (is_file($fixturePath) && DB::table('prayer_times')->count() === 0) {
            $fixture = json_decode(
                (string) file_get_contents($fixturePath),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            $rows = [];

            foreach ($fixture as $date => $times) {
                foreach ($times as $name => $hhmm) {
                    $at = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$hhmm, Wib::TIMEZONE)
                        ->setTimezone('UTC')
                        ->format('Y-m-d H:i:sP');
                    $rows[] = ['date' => $date, 'name' => $name, 'at' => $at];
                }
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('prayer_times')->insertOrIgnore($chunk);
            }
        }
    }
}

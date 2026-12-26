<?php

namespace App\Services\Bot;

use App\Models\Schedule;
use App\Services\Schedules\ConflictDetector;
use App\Support\Wib;

final class ScheduleReplyFormatter
{
    public function __construct(
        private readonly ConflictDetector $detector = new ConflictDetector,
    ) {}

    private const HARI = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    private const BULAN = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * @return array{text: string, buttons: list<list<array{text: string, callback_data: string}>>}
     */
    public function format(Schedule $schedule, ?string $clientName = null): array
    {
        $clientName ??= (string) ($schedule->client?->name ?? 'Klien');
        $status = $schedule->status->value;

        if ($status === 'belum_sepakat') {
            return [
                'text' => "Jadwal belum sepakat untuk {$clientName}, kode {$schedule->code}. Entri tampil di web untuk ditinjau admin.",
                'buttons' => [
                    [
                        $this->button('Batal', $schedule, 'batal'),
                        $this->button('Ubah', $schedule, 'ubah'),
                    ],
                ],
            ];
        }

        $date = Wib::fromUtc($schedule->starts_at);
        $tanggal = self::HARI[$date->dayOfWeek].', '.$date->day.' '.self::BULAN[$date->month].' '.$date->year;
        $waktu = $this->timeLabel($schedule);

        $prefix = match ($status) {
            'tentatif' => 'Jadwal tentatif tersimpan',
            'menunggu_konfirmasi' => 'Jadwal menunggu konfirmasi',
            default => 'Jadwal tersimpan',
        };

        $text = "{$prefix}: {$tanggal}, {$waktu}, klien {$clientName}, kode {$schedule->code}.";
        $warning = $this->conflictWarning($schedule);

        if ($warning !== null) {
            $text .= "\nPeringatan: {$warning}";
        }

        return [
            'text' => $text,
            'buttons' => [
                [
                    $this->button('Batal', $schedule, 'batal'),
                    $this->button('Ubah', $schedule, 'ubah'),
                    $this->button('Proses ulang', $schedule, 'replay'),
                ],
            ],
        ];
    }

    private function conflictWarning(Schedule $schedule): ?string
    {
        $conflicts = $this->detector->conflictsFor($schedule);

        if ($conflicts->isEmpty()) {
            return null;
        }

        $labels = $conflicts->map(static function (Schedule $conflict): string {
            $name = (string) ($conflict->client?->name ?? 'Klien');

            return "{$conflict->code} ({$name})";
        })->implode(', ');

        return "jadwal bentrok dengan {$labels}.";
    }

    private function timeLabel(Schedule $schedule): string
    {
        if ($schedule->time_exact && $schedule->starts_at !== null) {
            $start = Wib::fromUtc($schedule->starts_at);

            return 'pukul '.$start->format('H.i').' WIB';
        }

        if ($schedule->starts_at !== null && $schedule->window_end !== null) {
            $start = Wib::fromUtc($schedule->starts_at);
            $end = Wib::fromUtc($schedule->window_end);
            $label = match (true) {
                $start->hour >= 7 && $start->hour < 11 => 'pagi',
                $start->hour >= 11 && $start->hour < 15 => 'siang',
                $start->hour >= 15 && $start->hour < 18 => 'sore',
                $start->hour >= 18 && $start->hour < 21 => 'malam',
                default => 'jendela',
            };

            return $label.' '.$start->format('H.i').'–'.$end->format('H.i').' WIB';
        }

        return 'waktu belum pasti';
    }

    /**
     * @return array{text: string, callback_data: string}
     */
    private function button(string $text, Schedule $schedule, string $action): array
    {
        return [
            'text' => $text,
            'callback_data' => "j:{$schedule->id}:{$action}:{$schedule->version}",
        ];
    }
}

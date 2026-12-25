<?php

namespace App\Services\Parser\Decision;

use App\Services\Clients\MatchResult;
use App\Services\Parser\Time\ResolvedWhen;
use LogicException;

final class QuestionBuilder
{
    public const MAX_CALLBACK_BYTES = 64;

    public function callbackData(int $confirmationId, string $aksi, ?string $opsi = null): string
    {
        $data = 'c:'.$confirmationId.':'.$aksi;

        if ($opsi !== null && $opsi !== '') {
            $data .= ':'.$opsi;
        }

        if (strlen($data) > self::MAX_CALLBACK_BYTES) {
            throw new LogicException('callback_data melebihi 64 byte.');
        }

        return $data;
    }

    public function clientChoice(MatchResult $match, int $confirmationId = 0): Question
    {
        $buttons = [];
        $candidates = array_slice($match->candidates, 0, 3);

        foreach ($candidates as $index => $candidate) {
            $buttons[] = [
                'text' => $candidate['label'],
                'callback_data' => $this->callbackData($confirmationId, 'pilih', 'k'.$index),
            ];
        }

        $buttons[] = [
            'text' => 'Lainnya',
            'callback_data' => $this->callbackData($confirmationId, 'pilih', 'klain'),
        ];

        return new Question(
            'klien',
            'Klien yang dimaksud salah satu dari ini?',
            $buttons,
            1,
        );
    }

    public function clientUnknown(?string $rawName, int $confirmationId = 0): Question
    {
        $label = $rawName !== null && trim($rawName) !== '' ? trim($rawName) : 'ini';

        return new Question(
            'klien',
            "Klien \"{$label}\" belum dikenal. Buat klien baru?",
            [
                [
                    'text' => 'Klien baru',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'baru'),
                ],
                [
                    'text' => 'Batal',
                    'callback_data' => $this->callbackData($confirmationId, 'batal'),
                ],
            ],
            1,
        );
    }

    public function scheduleConfirmation(ResolvedWhen $resolved, int $confirmationId = 0): Question
    {
        $tanggal = $resolved->tanggalLengkapWib();
        $jam = $resolved->startsAt !== null
            ? $resolved->startsAt->setTimezone('Asia/Jakarta')->format('H:i')
            : 'belum jelas';
        $teks = "Konfirmasi jadwal {$tanggal} pukul {$jam} WIB?";

        return new Question(
            'tanggal',
            $teks,
            [
                [
                    'text' => 'Ya, simpan',
                    'callback_data' => $this->callbackData($confirmationId, 'ya'),
                ],
                [
                    'text' => 'Ubah',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            2,
        );
    }

    public function dateConfirm(string $dateLengkap, string $reason, int $confirmationId = 0): Question
    {
        $text = match ($reason) {
            'tanggal_lampau' => "Tanggal {$dateLengkap} sudah lewat. Tetap pakai tanggal itu?",
            'hari_ini_disebut' => "Hari yang disebut adalah hari ini ({$dateLengkap}). Tetap pakai tanggal itu?",
            'acuan_waktu_tidak_jelas' => "Waktu acuan tidak jelas. Pakai tanggal {$dateLengkap}?",
            default => "Pakai tanggal {$dateLengkap}?",
        };

        return new Question(
            'tanggal',
            $text,
            [
                [
                    'text' => 'Ya, benar',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'ya'),
                ],
                [
                    'text' => 'Ubah tanggal',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            2,
        );
    }

    public function dateAsk(int $confirmationId = 0): Question
    {
        return new Question(
            'tanggal',
            'Tanggal berapa yang dimaksud?',
            [
                [
                    'text' => 'Hari ini',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'hari_ini'),
                ],
                [
                    'text' => 'Besok',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'besok'),
                ],
                [
                    'text' => 'Lainnya',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            2,
        );
    }

    public function dateOrder(int $confirmationId = 0): Question
    {
        return new Question(
            'tanggal',
            'Urutan tanggal di percakapan ini hari/bulan atau bulan/hari?',
            [
                [
                    'text' => 'Hari/Bulan',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'dmy'),
                ],
                [
                    'text' => 'Bulan/Hari',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'mdy'),
                ],
            ],
            2,
        );
    }

    public function timeChoice(int $confirmationId = 0): Question
    {
        return new Question(
            'waktu',
            'Jam 7-9 itu pagi atau malam?',
            [
                [
                    'text' => 'Pagi',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'pagi'),
                ],
                [
                    'text' => 'Malam',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'malam'),
                ],
            ],
            2,
        );
    }

    public function timeConfirm(int $confirmationId = 0): Question
    {
        return new Question(
            'waktu',
            'Jam itu di luar rentang kunjungan 07.00-21.00. Tetap pakai jam tersebut?',
            [
                [
                    'text' => 'Tetap',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'ya'),
                ],
                [
                    'text' => 'Ubah jam',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            2,
        );
    }

    public function timeAsk(int $confirmationId = 0): Question
    {
        return new Question(
            'waktu',
            'Jam berapa yang dimaksud?',
            [
                [
                    'text' => 'Pagi',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'pagi'),
                ],
                [
                    'text' => 'Siang',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'siang'),
                ],
                [
                    'text' => 'Sore',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'sore'),
                ],
            ],
            2,
        );
    }

    public function prayerKeterangan(int $confirmationId = 0): Question
    {
        return new Question(
            'waktu',
            'Penanda salat perlu keterangan sebelum, setelah, atau sekitar?',
            [
                [
                    'text' => 'Sebelum',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'sebelum'),
                ],
                [
                    'text' => 'Setelah',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'setelah'),
                ],
                [
                    'text' => 'Sekitar',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'sekitar'),
                ],
            ],
            2,
        );
    }

    public function nominalAsk(int $confirmationId = 0): Question
    {
        return new Question(
            'nominal',
            'Berapa nominalnya?',
            [
                [
                    'text' => 'Ketik nominal',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'nominal'),
                ],
                [
                    'text' => 'Batal',
                    'callback_data' => $this->callbackData($confirmationId, 'batal'),
                ],
            ],
            3,
        );
    }

    public function nominalConfirm(?int $amount, string $reason, int $confirmationId = 0): Question
    {
        $nominal = $amount !== null
            ? 'Rp'.number_format($amount, 0, ',', '.')
            : 'yang dimaksud';

        $text = match ($reason) {
            'di_bawah_ambang' => "Nominal {$nominal} di bawah Rp100.000. Sudah benar?",
            'di_atas_ambang' => "Nominal {$nominal} di atas Rp1.000.000. Sudah benar?",
            'tanpa_satuan' => "Nominal {$nominal} tanpa satuan. Sudah benar?",
            default => "Nominal {$nominal} perlu dipastikan. Sudah benar?",
        };

        return new Question(
            'nominal',
            $text,
            [
                [
                    'text' => 'Sesuai',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'ya'),
                ],
                [
                    'text' => 'Ubah nominal',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            3,
        );
    }

    public function jenisConfirm(string $jenis, int $confirmationId = 0): Question
    {
        return new Question(
            'jenis',
            "Jenis entri ({$jenis}) kurang yakin. Pilih yang dimaksud?",
            [
                [
                    'text' => 'Jadwal',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'jadwal'),
                ],
                [
                    'text' => 'Pengeluaran',
                    'callback_data' => $this->callbackData($confirmationId, 'pilih', 'pengeluaran'),
                ],
                [
                    'text' => 'Batal',
                    'callback_data' => $this->callbackData($confirmationId, 'batal'),
                ],
            ],
            4,
        );
    }

    /**
     * @param  list<string>  $jobTypes
     */
    public function pekerjaanChoice(array $jobTypes, int $confirmationId = 0): Question
    {
        $labels = [
            'laptop_komputer' => 'Laptop/Komputer',
            'cctv' => 'CCTV',
            'listrik_jaringan' => 'Listrik & Jaringan',
            'lainnya' => 'Lainnya',
        ];
        $buttons = [];

        foreach (array_values(array_unique($jobTypes)) as $index => $jobType) {
            $buttons[] = [
                'text' => $labels[$jobType] ?? $jobType,
                'callback_data' => $this->callbackData($confirmationId, 'pilih', 'p'.$index),
            ];
        }

        if ($buttons === []) {
            $buttons[] = [
                'text' => 'Lainnya',
                'callback_data' => $this->callbackData($confirmationId, 'pilih', 'plainnya'),
            ];
        }

        return new Question(
            'pekerjaan',
            'Klien punya lebih dari satu pekerjaan terbuka. Pekerjaan mana yang dimaksud?',
            $buttons,
            4,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    public function entryChoice(array $entries, int $confirmationId = 0): Question
    {
        $buttons = [];
        $limit = min(3, count($entries));

        for ($index = 0; $index < $limit; $index++) {
            $jenis = is_string($entries[$index]['jenis'] ?? null) ? $entries[$index]['jenis'] : 'entri';
            $buttons[] = [
                'text' => 'Entri '.($index + 1).': '.$jenis,
                'callback_data' => $this->callbackData($confirmationId, 'pilih', 'e'.$index),
            ];
        }

        if (count($entries) > 3) {
            $buttons[] = [
                'text' => 'Lainnya',
                'callback_data' => $this->callbackData($confirmationId, 'pilih', 'elain'),
            ];
        }

        return new Question(
            'entri',
            'Ada lebih dari satu entri yang berbeda. Entri mana yang dimaksud?',
            $buttons,
            1,
        );
    }

    public function generic(string $reason, int $confirmationId = 0): Question
    {
        $text = match ($reason) {
            'lebih_dari_satu_entri' => 'Ada lebih dari satu entri yang berbeda. Entri mana yang dimaksud?',
            'terlalu_banyak_entri' => 'Entri yang terdeteksi terlalu banyak. Mohon konfirmasi.',
            'pekerjaan_perlu_dipilih' => 'Pekerjaan mana yang dimaksud?',
            'jenis_keyakinan_rendah' => 'Jenis entri kurang yakin. Sudah benar?',
            'bentrok' => 'Entri ini mirip atau bentrok dengan data lain. Perlu dipastikan.',
            'tanpa_header' => 'Percakapan tanpa header perlu dikonfirmasi.',
            default => 'Perlu konfirmasi untuk: '.$reason,
        };

        return new Question(
            'lain',
            $text,
            [
                [
                    'text' => 'Ya',
                    'callback_data' => $this->callbackData($confirmationId, 'ya'),
                ],
                [
                    'text' => 'Ubah',
                    'callback_data' => $this->callbackData($confirmationId, 'ubah'),
                ],
            ],
            4,
        );
    }
}

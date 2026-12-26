<?php

namespace App\Services\Bot;

use App\Models\Expense;
use Carbon\CarbonImmutable;

final class ExpenseReplyFormatter
{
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
    public function format(Expense $expense, ?string $clientName = null): array
    {
        $expense->loadMissing(['category', 'client', 'schedule']);

        $status = $expense->status->value;
        $prefix = match ($status) {
            'menunggu_konfirmasi' => 'Pengeluaran menunggu konfirmasi',
            default => 'Pengeluaran tersimpan',
        };

        $date = CarbonImmutable::parse($expense->spent_on->toDateString(), 'UTC');
        $tanggal = self::HARI[$date->dayOfWeek].', '.$date->day.' '.self::BULAN[$date->month].' '.$date->year;

        $categoryName = (string) ($expense->category?->name ?? 'lain-lain');
        $itemName = $expense->item_name !== null && trim($expense->item_name) !== ''
            ? trim($expense->item_name)
            : $categoryName;
        $nominal = 'Rp '.number_format((int) $expense->amount, 0, ',', '.');
        $statusLabel = match ($status) {
            'belum_dibayar' => 'belum dibayar',
            'menunggu_konfirmasi' => 'menunggu konfirmasi',
            default => 'sudah dibayar',
        };

        $parts = [
            "{$prefix}: {$expense->code}",
            $tanggal,
            $itemName,
            "kategori {$categoryName}",
            "nominal {$nominal}",
        ];

        $clientName ??= $expense->client?->name;

        if (is_string($clientName) && trim($clientName) !== '') {
            $parts[] = 'klien '.trim($clientName);
        }

        if ($expense->schedule !== null) {
            $parts[] = 'pekerjaan '.$expense->schedule->code;
        }

        $parts[] = 'status '.$statusLabel;

        return [
            'text' => implode(', ', $parts).'.',
            'buttons' => [
                [
                    $this->button('Batal', $expense, 'batal'),
                    $this->button('Ubah', $expense, 'ubah'),
                    $this->button('Proses ulang', $expense, 'replay'),
                ],
            ],
        ];
    }

    /**
     * @return array{text: string, callback_data: string}
     */
    private function button(string $text, Expense $expense, string $action): array
    {
        return [
            'text' => $text,
            'callback_data' => "p:{$expense->id}:{$action}:{$expense->version}",
        ];
    }
}

<?php

namespace App\Services\Expenses;

use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Services\Audit\EntryWriter;
use App\Services\Schedules\EntryCodeGenerator;
use App\Support\Wib;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ExpenseWriter
{
    /**
     * @var list<string>
     */
    private const ALLOWED_STATUSES = ['sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'];

    /**
     * @var array<string, string>
     */
    private const CATEGORY_ALIASES = [
        'material' => 'material instalasi',
    ];

    public function __construct(
        private readonly EntryWriter $entries,
        private readonly EntryCodeGenerator $codes,
    ) {}

    public function createFromBot(
        ExpenseDraft $draft,
        string $status,
        string $source,
        ?int $parseResultId,
        ?string $actor = null,
    ): Expense {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException("Status pengeluaran bot tidak dikenal: {$status}.");
        }

        $data = $draft->toArray();

        return DB::transaction(function () use ($data, $status, $source, $parseResultId, $actor): Expense {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            if ($parseResultId !== null) {
                DB::selectOne(
                    'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                    ['expense_parse:'.$parseResultId],
                );

                $existing = Expense::withTrashed()
                    ->where('parse_result_id', $parseResultId)
                    ->first();

                if ($existing instanceof Expense) {
                    return $existing;
                }
            }

            $amount = $data['amount'] ?? null;

            if (! is_int($amount) || $amount <= 0) {
                throw new InvalidArgumentException('Nominal pengeluaran wajib bilangan bulat positif.');
            }

            $category = $this->resolveCategory($data['category'] ?? null);
            $itemName = $this->nullableString($data['item_name'] ?? $data['nama_barang'] ?? null);

            if (strtolower($category->name) === 'sparepart' && $itemName === null) {
                throw new InvalidArgumentException('Nama barang wajib diisi untuk kategori sparepart.');
            }

            $spentOn = $this->resolveDate($data['tanggal_wib'] ?? $data['spent_on'] ?? null)
                ?? Wib::today()->toDateString();
            $paidOn = $status === 'sudah_dibayar' ? $spentOn : null;

            $clientId = $this->resolveClientId($data['client_id'] ?? null);
            $scheduleId = $this->resolveScheduleId($data['schedule_id'] ?? null, $clientId);

            if ($clientId === null && $scheduleId !== null) {
                $clientId = (int) Schedule::query()->whereKey($scheduleId)->value('client_id');
            }

            $telegramId = $data['telegram_id'] ?? null;
            $resolvedActor = $actor ?? (is_scalar($telegramId) ? (string) $telegramId : 'bot');

            $expense = new Expense([
                'code' => $this->codes->next('P'),
                'category_id' => $category->id,
                'client_id' => $clientId,
                'schedule_id' => $scheduleId,
                'parse_result_id' => $parseResultId,
                'document_item_id' => null,
                'amount' => $amount,
                'spent_on' => $spentOn,
                'item_name' => $itemName,
                'supplier' => $this->nullableString($data['supplier'] ?? $data['pemasok'] ?? null),
                'notes' => $this->nullableString($data['notes'] ?? $data['catatan'] ?? null),
                'paid_on' => $paidOn,
                'status' => $status,
                'version' => 1,
            ]);

            $created = $this->entries->create($expense, $resolvedActor, $source, $parseResultId);

            /** @var Expense $created */
            return $created;
        });
    }

    private function resolveCategory(mixed $value): ExpenseCategory
    {
        $active = ExpenseCategory::query()
            ->where('is_active', true)
            ->get();

        $byName = [];

        foreach ($active as $category) {
            $byName[mb_strtolower(trim($category->name))] = $category;
        }

        $requested = mb_strtolower(trim((string) ($value ?? '')));
        $target = self::CATEGORY_ALIASES[$requested] ?? $requested;
        $resolved = $byName[$target] ?? $byName['lain-lain'] ?? null;

        if (! $resolved instanceof ExpenseCategory) {
            throw new InvalidArgumentException("Kategori pengeluaran aktif tidak tersedia: {$target}.");
        }

        return $resolved;
    }

    private function resolveClientId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        $id = (int) $value;

        if (! Client::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException("Klien pengeluaran tidak ditemukan: {$id}.");
        }

        return $id;
    }

    private function resolveScheduleId(mixed $value, ?int $clientId): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        $id = (int) $value;
        $schedule = Schedule::query()->whereKey($id)->first();

        if (! $schedule instanceof Schedule) {
            throw new InvalidArgumentException("Jadwal pengeluaran tidak ditemukan: {$id}.");
        }

        if ($clientId !== null && (int) $schedule->client_id !== $clientId) {
            throw new InvalidArgumentException('Jadwal pengeluaran bukan milik klien yang dipilih.');
        }

        return $id;
    }

    private function resolveDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $matches) !== 1) {
            return null;
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        return $matches[1].'-'.$matches[2].'-'.$matches[3];
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

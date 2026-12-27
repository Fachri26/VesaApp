<?php

namespace App\Services\Replay;

use App\Enums\EntryType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Memetakan draft hasil DecisionEngine ke kolom entri serta menyusun diff tampilan
 * sebelum/sesudah dari snapshot versi terakhir.
 */
final class ReplayDraftMapper
{
    private const SCHEDULE_JOB_TYPES = ['laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'];

    private const SCHEDULE_STATUSES = ['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat'];

    private const LABELS = [
        'schedule' => [
            'client_id' => 'Klien',
            'contact_id' => 'Kontak',
            'job_type' => 'Jenis pekerjaan',
            'starts_at' => 'Tanggal & jam',
            'window_end' => 'Akhir jendela',
            'duration_min' => 'Durasi',
            'time_exact' => 'Jam pasti',
            'location' => 'Lokasi',
            'problem' => 'Masalah',
            'status' => 'Status',
        ],
        'expense' => [
            'category_id' => 'Kategori',
            'client_id' => 'Klien',
            'schedule_id' => 'Jadwal',
            'amount' => 'Nominal',
            'spent_on' => 'Tanggal',
            'item_name' => 'Nama barang',
            'supplier' => 'Pemasok',
            'notes' => 'Catatan',
            'paid_on' => 'Tanggal bayar',
            'status' => 'Status',
        ],
    ];

    public function typeForDraft(array $draft): EntryType
    {
        return ($draft['jenis'] ?? null) === 'pengeluaran'
            ? EntryType::Expense
            : EntryType::Schedule;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function changes(EntryType $type, array $draft, ?Model $old = null): array
    {
        if ($type === EntryType::Expense) {
            return $this->expenseChanges($draft, $old instanceof Expense ? $old : null);
        }

        return $this->scheduleChanges($draft, $old instanceof Schedule ? $old : null);
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function scheduleChanges(array $draft, ?Schedule $old = null): array
    {
        $jobType = is_string($draft['job_type'] ?? null) && in_array($draft['job_type'], self::SCHEDULE_JOB_TYPES, true)
            ? $draft['job_type']
            : ($old?->job_type?->value ?? 'lainnya');

        $status = is_string($draft['status'] ?? null) && in_array($draft['status'], self::SCHEDULE_STATUSES, true)
            ? $draft['status']
            : ((bool) ($draft['tentative'] ?? false) ? 'tentatif' : ($old?->status?->value ?? 'terjadwal'));

        $startsAt = $status === 'belum_sepakat'
            ? null
            : ($this->utcString($draft['starts_at'] ?? null) ?? $this->modelUtc($old?->starts_at));
        $windowEnd = $status === 'belum_sepakat'
            ? null
            : ($this->utcString($draft['window_end'] ?? null) ?? $this->modelUtc($old?->window_end));

        $duration = (int) ($draft['duration_min'] ?? 0);

        if ($duration <= 0) {
            $duration = $old !== null
                ? (int) $old->duration_min
                : max(1, (int) Settings::get('schedule.duration_default_min'));
        }

        $location = is_string($draft['location'] ?? null) && trim($draft['location']) !== ''
            ? trim($draft['location'])
            : ($old?->location ?? null);
        $problem = is_string($draft['problem'] ?? null)
            ? $draft['problem']
            : ($old?->problem ?? null);

        $changes = [
            'job_type' => $jobType,
            'starts_at' => $startsAt,
            'window_end' => $windowEnd,
            'duration_min' => $duration,
            'time_exact' => (bool) ($draft['time_exact'] ?? false),
            'location' => $location,
            'problem' => $problem,
            'status' => $status,
        ];

        if (is_numeric($draft['client_id'] ?? null) && (int) $draft['client_id'] > 0) {
            $changes['client_id'] = (int) $draft['client_id'];
        } elseif ($old !== null) {
            $changes['client_id'] = (int) $old->client_id;
        }

        if (array_key_exists('contact_id', $draft)) {
            $changes['contact_id'] = is_numeric($draft['contact_id']) ? (int) $draft['contact_id'] : null;
        } elseif ($old !== null) {
            $changes['contact_id'] = $old->contact_id !== null ? (int) $old->contact_id : null;
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function expenseChanges(array $draft, ?Expense $old = null): array
    {
        $status = ($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';
        $spentOn = $this->dateString($draft['tanggal_wib'] ?? $draft['spent_on'] ?? null)
            ?? $old?->spent_on?->toDateString()
            ?? Wib::today()->toDateString();
        $categoryId = $this->resolveCategoryId($draft['category'] ?? null)
            ?? ($old !== null ? (int) $old->category_id : null);
        $amount = is_int($draft['amount'] ?? null) && $draft['amount'] > 0
            ? $draft['amount']
            : ($old !== null ? (int) $old->amount : null);

        $changes = [
            'amount' => $amount,
            'spent_on' => $spentOn,
            'item_name' => $this->nullableString($draft['item_name'] ?? $draft['nama_barang'] ?? null),
            'supplier' => $this->nullableString($draft['supplier'] ?? $draft['pemasok'] ?? null),
            'notes' => $this->nullableString($draft['notes'] ?? $draft['catatan'] ?? null),
            'paid_on' => $status === 'sudah_dibayar' ? $spentOn : null,
            'status' => $status,
        ];

        if ($categoryId !== null) {
            $changes['category_id'] = $categoryId;
        }

        if (array_key_exists('client_id', $draft)) {
            $changes['client_id'] = is_numeric($draft['client_id']) && (int) $draft['client_id'] > 0
                ? (int) $draft['client_id']
                : null;
        } elseif ($old !== null) {
            $changes['client_id'] = $old->client_id !== null ? (int) $old->client_id : null;
        }

        if (array_key_exists('schedule_id', $draft)) {
            $changes['schedule_id'] = is_numeric($draft['schedule_id']) && (int) $draft['schedule_id'] > 0
                ? (int) $draft['schedule_id']
                : null;
        } elseif ($old !== null) {
            $changes['schedule_id'] = $old->schedule_id !== null ? (int) $old->schedule_id : null;
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $oldSnapshot
     * @param  array<string, mixed>  $newChanges
     */
    public function diff(EntryType $type, array $oldSnapshot, array $newChanges): ReplayDiff
    {
        $changes = [];

        foreach ($newChanges as $column => $newValue) {
            if (! is_string($column)) {
                continue;
            }

            $oldValue = $oldSnapshot[$column] ?? null;

            if ($this->normalize($type, $column, $oldValue) === $this->normalize($type, $column, $newValue)) {
                continue;
            }

            $changes[$column] = [
                'label' => self::LABELS[$type->value][$column] ?? $column,
                'old' => $this->display($type, $column, $oldValue),
                'new' => $this->display($type, $column, $newValue),
            ];
        }

        return new ReplayDiff($changes);
    }

    /**
     * Diff saat jenis entri berubah: kolom lama ditampilkan menjadi "-" dan kolom baru dari "-".
     *
     * @param  array<string, mixed>  $oldSnapshot
     * @param  array<string, mixed>  $newChanges
     */
    public function typeChangeDiff(EntryType $oldType, array $oldSnapshot, EntryType $newType, array $newChanges): ReplayDiff
    {
        $changes = [];

        foreach (self::LABELS[$oldType->value] as $column => $label) {
            $oldValue = $oldSnapshot[$column] ?? null;

            if ($this->normalize($oldType, $column, $oldValue) === '') {
                continue;
            }

            $changes['old_'.$column] = [
                'label' => $label,
                'old' => $this->display($oldType, $column, $oldValue),
                'new' => '-',
            ];
        }

        foreach ($newChanges as $column => $newValue) {
            if (! is_string($column) || $this->normalize($newType, $column, $newValue) === '') {
                continue;
            }

            $changes['new_'.$column] = [
                'label' => self::LABELS[$newType->value][$column] ?? $column,
                'old' => '-',
                'new' => $this->display($newType, $column, $newValue),
            ];
        }

        return new ReplayDiff($changes);
    }

    public function label(EntryType $type, string $column): string
    {
        return self::LABELS[$type->value][$column] ?? $column;
    }

    public function display(EntryType $type, string $column, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        if ($column === 'client_id') {
            $name = DB::table('clients')->where('id', (int) $value)->value('name');

            return is_string($name) && trim($name) !== '' ? trim($name) : '#'.(int) $value;
        }

        if ($column === 'category_id') {
            $name = ExpenseCategory::query()->whereKey((int) $value)->value('name');

            return is_string($name) && trim($name) !== '' ? trim($name) : '#'.(int) $value;
        }

        if ($column === 'schedule_id') {
            $code = DB::table('schedules')->where('id', (int) $value)->value('code');

            return is_string($code) && trim($code) !== '' ? trim($code) : '#'.(int) $value;
        }

        if ($column === 'contact_id') {
            $name = DB::table('contacts')->where('id', (int) $value)->value('name');

            return is_string($name) && trim($name) !== '' ? trim($name) : '#'.(int) $value;
        }

        if (in_array($column, ['starts_at', 'window_end'], true)) {
            return $this->formatDateTime($value);
        }

        if (in_array($column, ['spent_on', 'paid_on'], true)) {
            return $this->formatDate($value);
        }

        if ($column === 'amount') {
            return 'Rp '.number_format((int) $value, 0, ',', '.');
        }

        if ($column === 'duration_min') {
            return ((int) $value).' menit';
        }

        if ($column === 'time_exact') {
            return (bool) $value ? 'Ya' : 'Tidak';
        }

        if ($column === 'job_type') {
            return match ((string) $value) {
                'laptop_komputer' => 'laptop/komputer',
                'cctv' => 'CCTV',
                'listrik_jaringan' => 'listrik/jaringan',
                default => 'lainnya',
            };
        }

        if ($column === 'status') {
            return match ((string) $value) {
                'menunggu_konfirmasi' => 'menunggu konfirmasi',
                'belum_sepakat' => 'belum sepakat',
                'sudah_dibayar' => 'sudah dibayar',
                'belum_dibayar' => 'belum dibayar',
                default => (string) $value,
            };
        }

        return (string) $value;
    }

    private function normalize(EntryType $type, string $column, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (in_array($column, ['starts_at', 'window_end'], true)) {
            return CarbonImmutable::parse((string) $value)->setTimezone('UTC')->format('Y-m-d H:i:s');
        }

        if (in_array($column, ['spent_on', 'paid_on'], true)) {
            return CarbonImmutable::parse((string) $value)->format('Y-m-d');
        }

        if (in_array($column, ['time_exact'], true)) {
            return (bool) $value ? '1' : '0';
        }

        if (in_array($column, ['amount', 'duration_min', 'client_id', 'contact_id', 'schedule_id', 'category_id'], true)) {
            return (string) (int) $value;
        }

        if ($column === 'status') {
            return (string) $value;
        }

        return (string) $value;
    }

    private function formatDateTime(mixed $value): string
    {
        $date = CarbonImmutable::parse((string) $value)->setTimezone('UTC');

        return Wib::fromUtc($date)->format('d/m/Y H:i').' WIB';
    }

    private function formatDate(mixed $value): string
    {
        return CarbonImmutable::parse((string) $value)->format('d/m/Y');
    }

    private function resolveCategoryId(mixed $value): ?int
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $requested = mb_strtolower(trim($value));
        $aliases = ['material' => 'material instalasi'];
        $target = $aliases[$requested] ?? $requested;
        $categories = ExpenseCategory::query()->where('is_active', true)->get();

        foreach ($categories as $category) {
            $name = mb_strtolower(trim((string) $category->name));

            if ($name === $target || $name === $requested) {
                return (int) $category->id;
            }
        }

        return null;
    }

    private function utcString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d H:i:sP');
    }

    private function modelUtc(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value)->setTimezone('UTC')->format('Y-m-d H:i:sP');
    }

    private function dateString(mixed $value): ?string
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

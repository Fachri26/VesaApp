<?php

namespace App\Services\Conflicts\Handlers;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Services\Audit\EntryVersionService;
use App\Services\Audit\EntryWriter;
use App\Services\Conflicts\ConflictHandler;
use App\Services\Conflicts\ConflictOption;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Schedules\ScheduleConflictException;
use App\Services\Schedules\ScheduleWriter;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class K1Handler implements ConflictHandler
{
    private const SCHEDULE_JOB_TYPES = ['laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'];

    private const SCHEDULE_STATUSES = ['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat'];

    public function __construct(
        private readonly EntryWriter $entries,
        private readonly EntryVersionService $versions,
        private readonly ScheduleWriter $schedules,
        private readonly ExpenseWriter $expenses,
    ) {}

    public function kind(): string
    {
        return ConflictKind::K1->value;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return [
            ConflictOption::K1_UBAH => 'Ubah entri lama',
            ConflictOption::K1_TAMBAH => 'Tambah entri baru',
            ConflictOption::K1_ABAIKAN => 'Abaikan',
        ];
    }

    public function defaultOption(): string
    {
        return 'A';
    }

    public function apply(ConflictCase $case, string $option, string $actor): void
    {
        if (! in_array($option, [ConflictOption::K1_UBAH, ConflictOption::K1_TAMBAH, ConflictOption::K1_ABAIKAN], true)) {
            throw new InvalidArgumentException('Opsi tidak dikenal untuk kasus K1.');
        }

        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $draft = is_array($proposed['new'] ?? null) ? $proposed['new'] : [];

        if ($option === ConflictOption::K1_ABAIKAN) {
            $proposed['result_action'] = 'abaikan';
            $case->proposed = $proposed;

            return;
        }

        if ($draft === []) {
            throw new InvalidArgumentException('Data entri baru pada kasus K1 tidak lengkap.');
        }

        $source = preg_match('/^\d+$/', $actor) === 1 ? 'bot' : 'admin';
        $parseResultId = $case->parse_result_id !== null ? (int) $case->parse_result_id : null;
        $jenis = (string) ($draft['jenis'] ?? $proposed['jenis'] ?? '');

        if ($option === ConflictOption::K1_UBAH) {
            $this->updateOldEntry($case, $proposed, $draft, $jenis, $actor, $source, $parseResultId);

            return;
        }

        $this->createNewEntry($case, $proposed, $draft, $jenis, $actor, $source, $parseResultId);
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $draft
     */
    private function updateOldEntry(
        ConflictCase $case,
        array $proposed,
        array $draft,
        string $jenis,
        string $actor,
        string $source,
        ?int $parseResultId,
    ): void {
        $candidateId = (int) ($proposed['candidate_id'] ?? 0);

        if ($candidateId < 1) {
            throw new InvalidArgumentException('Entri lama pada kasus K1 tidak ditemukan.');
        }

        if ($jenis === 'jadwal') {
            if ($this->versions->wasManuallyEdited(EntryType::Schedule, $candidateId)) {
                throw new InvalidArgumentException('Entri lama sudah diedit admin; alihkan ke K2.');
            }

            $old = Schedule::withTrashed()->find($candidateId);

            if (! $old instanceof Schedule || $old->trashed()) {
                throw new InvalidArgumentException('Jadwal lama pada kasus K1 tidak ditemukan.');
            }

            $changes = $this->scheduleChanges($draft, $old);
            $updated = $this->entries->update($old, (int) $old->version, $changes, $actor, $source, $parseResultId);
            $proposed['result_action'] = 'ubah';
            $proposed['result_entry_id'] = (int) $updated->getKey();
            $proposed['result_code'] = (string) $updated->getAttribute('code');
            $case->proposed = $proposed;

            return;
        }

        if ($jenis === 'pengeluaran') {
            if ($this->versions->wasManuallyEdited(EntryType::Expense, $candidateId)) {
                throw new InvalidArgumentException('Entri lama sudah diedit admin; alihkan ke K2.');
            }

            $old = Expense::withTrashed()->find($candidateId);

            if (! $old instanceof Expense || $old->trashed()) {
                throw new InvalidArgumentException('Pengeluaran lama pada kasus K1 tidak ditemukan.');
            }

            $changes = $this->expenseChanges($draft, $old);
            $updated = $this->entries->update($old, (int) $old->version, $changes, $actor, $source, $parseResultId);
            $proposed['result_action'] = 'ubah';
            $proposed['result_entry_id'] = (int) $updated->getKey();
            $proposed['result_code'] = (string) $updated->getAttribute('code');
            $case->proposed = $proposed;

            return;
        }

        throw new InvalidArgumentException('Jenis entri pada kasus K1 tidak dikenal.');
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $draft
     */
    private function createNewEntry(
        ConflictCase $case,
        array $proposed,
        array $draft,
        string $jenis,
        string $actor,
        string $source,
        ?int $parseResultId,
    ): void {
        try {
            if ($jenis === 'jadwal') {
                $status = is_string($draft['status'] ?? null) && in_array($draft['status'], self::SCHEDULE_STATUSES, true)
                    ? $draft['status']
                    : ((bool) ($draft['tentative'] ?? false) ? 'tentatif' : 'terjadwal');
                $created = $this->schedules->createFromBot(
                    EntryDraft::fromArray($draft),
                    $status,
                    $source,
                    $parseResultId,
                    $actor,
                );
            } elseif ($jenis === 'pengeluaran') {
                $status = ($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';
                $created = $this->expenses->createFromBot(
                    ExpenseDraft::fromArray($draft),
                    $status,
                    $source,
                    $parseResultId,
                    $actor,
                );
            } else {
                throw new InvalidArgumentException('Jenis entri pada kasus K1 tidak dikenal.');
            }
        } catch (ScheduleConflictException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        }

        $proposed['result_action'] = 'tambah';
        $proposed['saved_new_entry_id'] = (int) $created->getKey();
        $proposed['result_entry_id'] = (int) $created->getKey();
        $proposed['result_code'] = (string) $created->getAttribute('code');
        $case->proposed = $proposed;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function scheduleChanges(array $draft, Schedule $old): array
    {
        $jobType = is_string($draft['job_type'] ?? null) && in_array($draft['job_type'], self::SCHEDULE_JOB_TYPES, true)
            ? $draft['job_type']
            : $old->job_type->value;

        $status = is_string($draft['status'] ?? null) && in_array($draft['status'], self::SCHEDULE_STATUSES, true)
            ? $draft['status']
            : ((bool) ($draft['tentative'] ?? false) ? 'tentatif' : 'terjadwal');

        $changes = [
            'job_type' => $jobType,
            'starts_at' => $this->utcString($draft['starts_at'] ?? null),
            'window_end' => $this->utcString($draft['window_end'] ?? null),
            'duration_min' => (int) ($draft['duration_min'] ?? $old->duration_min),
            'time_exact' => (bool) ($draft['time_exact'] ?? false),
            'location' => is_string($draft['location'] ?? null) ? $draft['location'] : $old->location,
            'problem' => is_string($draft['problem'] ?? null) ? $draft['problem'] : $old->problem,
            'status' => $status,
        ];

        if (is_numeric($draft['client_id'] ?? null) && (int) $draft['client_id'] > 0) {
            $changes['client_id'] = (int) $draft['client_id'];
        }

        if (array_key_exists('contact_id', $draft)) {
            $changes['contact_id'] = is_numeric($draft['contact_id']) ? (int) $draft['contact_id'] : null;
        }

        if ($changes['duration_min'] <= 0) {
            $changes['duration_min'] = (int) $old->duration_min;
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function expenseChanges(array $draft, Expense $old): array
    {
        $spentOn = is_string($draft['tanggal_wib'] ?? null)
            ? $draft['tanggal_wib']
            : $old->spent_on->toDateString();
        $status = ($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';
        $categoryId = $this->resolveCategoryId($draft['category'] ?? null) ?? (int) $old->category_id;

        $changes = [
            'category_id' => $categoryId,
            'amount' => is_int($draft['amount'] ?? null) && $draft['amount'] > 0 ? $draft['amount'] : (int) $old->amount,
            'spent_on' => $spentOn,
            'item_name' => $this->nullableString($draft['item_name'] ?? $draft['nama_barang'] ?? null),
            'supplier' => $this->nullableString($draft['supplier'] ?? $draft['pemasok'] ?? null),
            'notes' => $this->nullableString($draft['notes'] ?? $draft['catatan'] ?? null),
            'paid_on' => $status === 'sudah_dibayar' ? $spentOn : null,
            'status' => $status,
        ];

        if (array_key_exists('client_id', $draft)) {
            $changes['client_id'] = is_numeric($draft['client_id']) && (int) $draft['client_id'] > 0
                ? (int) $draft['client_id']
                : null;
        }

        if (array_key_exists('schedule_id', $draft)) {
            $changes['schedule_id'] = is_numeric($draft['schedule_id']) && (int) $draft['schedule_id'] > 0
                ? (int) $draft['schedule_id']
                : null;
        }

        return $changes;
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

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

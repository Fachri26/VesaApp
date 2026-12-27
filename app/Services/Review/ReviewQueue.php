<?php

namespace App\Services\Review;

use App\Enums\EntryType;
use App\Enums\ExpenseStatus;
use App\Enums\MessageStatus;
use App\Enums\ScheduleStatus;
use App\Models\Client;
use App\Models\ConflictCase;
use App\Models\Document;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Replay\ReplayDraftMapper;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ReviewQueue
{
    public const RETENTION_DAYS = 30;

    /**
     * K10 dan K12 adalah aturan tetap sehingga tidak tampil sebagai kasus beropsi.
     *
     * @var list<string>
     */
    private const CONFLICT_KINDS = ['K1', 'K2', 'K3', 'K4', 'K5', 'K6', 'K7', 'K8', 'K9', 'K11'];

    private const CONFLICT_LABELS = [
        'K1' => 'Entri mirip',
        'K2' => 'Entri manual dan hasil proses ulang',
        'K3' => 'Jadwal dan pengeluaran mirip',
        'K4' => 'Jadwal bertumpang tindih',
        'K5' => 'Klien duplikat',
        'K6' => 'Pengeluaran ganda',
        'K7' => 'Pesan duplikat',
        'K8' => 'Kelebihan bayar',
        'K9' => 'Pembayaran mirip',
        'K11' => 'Dokumen terkunci',
    ];

    public function __construct(
        private readonly ConflictCaseService $conflicts,
        private readonly ReplayDraftMapper $mapper,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function menungguKonfirmasi(): array
    {
        $schedules = Schedule::query()
            ->with(['client:id,name', 'parseResult:id,created_at'])
            ->whereNull('deleted_at')
            ->where('status', ScheduleStatus::MenungguKonfirmasi->value)
            ->orderBy('id')
            ->get();

        $expenses = Expense::query()
            ->with(['client:id,name', 'category:id,name', 'parseResult:id,created_at'])
            ->whereNull('deleted_at')
            ->where('status', ExpenseStatus::MenungguKonfirmasi->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($schedules as $schedule) {
            $rows[] = [
                'sort' => $this->timestamp($schedule->parseResult?->created_at ?? $schedule->starts_at),
                'row' => $this->scheduleRow($schedule, 'Konfirmasi belum dijawab', 'menunggu_konfirmasi'),
            ];
        }

        foreach ($expenses as $expense) {
            $rows[] = [
                'sort' => $this->timestamp($expense->created_at ?? $expense->spent_on),
                'row' => $this->expenseRow($expense, 'Pengeluaran menunggu konfirmasi', 'menunggu_konfirmasi'),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['sort'], $a['row']['id']] <=> [$b['sort'], $b['row']['id']]);

        return array_values(array_map(static fn (array $item): array => $item['row'], $rows));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function belumSepakat(): array
    {
        $schedules = Schedule::query()
            ->with(['client:id,name', 'parseResult:id,created_at'])
            ->whereNull('deleted_at')
            ->where('status', ScheduleStatus::BelumSepakat->value)
            ->orderBy('id')
            ->get();

        $rows = $schedules->map(function (Schedule $schedule): array {
            $row = $this->scheduleRow($schedule, 'Jadwal belum sepakat', 'belum_sepakat');
            $row['can_confirm'] = false;

            return [
                'sort' => $this->timestamp($schedule->parseResult?->created_at ?? $schedule->starts_at),
                'row' => $row,
            ];
        })->all();

        usort($rows, static fn (array $a, array $b): int => [$a['sort'], $a['row']['id']] <=> [$b['sort'], $b['row']['id']]);

        return array_values(array_map(static fn (array $item): array => $item['row'], $rows));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function bentrok(): array
    {
        return $this->conflicts->openCases()
            ->filter(static fn (ConflictCase $case): bool => in_array($case->kind->value, self::CONFLICT_KINDS, true))
            ->map(fn (ConflictCase $case): array => $this->conflictRow($case))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pesanGagal(): array
    {
        $messages = IncomingMessage::query()
            ->select([
                'id',
                'update_type',
                'telegram_id',
                'status',
                'last_error',
                'received_at',
                'attempts',
            ])
            ->selectRaw("(raw_text IS NOT NULL AND btrim(raw_text) <> '') AS has_raw_text")
            ->where('status', MessageStatus::Gagal->value)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get();

        $today = Wib::today()->startOfDay();

        return $messages->map(function (IncomingMessage $message) use ($today): array {
            $receivedAt = $message->received_at;
            $receivedDay = $receivedAt !== null
                ? Wib::fromUtc($receivedAt)->startOfDay()
                : $today;
            $elapsed = (int) $receivedDay->diffInDays($today);
            $remaining = max(0, self::RETENTION_DAYS - $elapsed);
            $hasRawText = (bool) ($message->getAttribute('has_raw_text') ?? false);

            return [
                'key' => 'message-'.$message->id,
                'type' => 'message',
                'id' => (int) $message->id,
                'message_id' => (int) $message->id,
                'code' => null,
                'reason' => (string) ($message->last_error ?? 'tidak_diketahui'),
                'last_error' => $message->last_error,
                'title' => 'Pesan gagal diproses',
                'detail' => 'Alasan: '.($message->last_error ?? 'tidak diketahui'),
                'client_name' => null,
                'source' => 'bot',
                'source_label' => 'Telegram',
                'time' => $receivedAt?->toIso8601String(),
                'status' => 'gagal',
                'status_label' => 'Pesan gagal',
                'remaining_days' => $remaining,
                'retention_days' => self::RETENTION_DAYS,
                'can_replay' => $hasRawText,
                'disabled_reason' => $hasRawText ? null : 'Pesan asli sudah dihapus; tidak dapat diproses ulang.',
                'can_confirm' => false,
                'can_edit' => false,
                'can_delete' => false,
            ];
        })->values()->all();
    }

    /**
     * @return array{menunggu_konfirmasi: int, belum_sepakat: int, bentrok: int, pesan_gagal: int, total: int}
     */
    public function counts(): array
    {
        $menunggu = Schedule::query()
            ->whereNull('deleted_at')
            ->where('status', ScheduleStatus::MenungguKonfirmasi->value)
            ->count()
            + Expense::query()
                ->whereNull('deleted_at')
                ->where('status', ExpenseStatus::MenungguKonfirmasi->value)
                ->count();

        $belumSepakat = Schedule::query()
            ->whereNull('deleted_at')
            ->where('status', ScheduleStatus::BelumSepakat->value)
            ->count();

        $bentrok = ConflictCase::query()
            ->whereNull('resolved_at')
            ->whereIn('kind', self::CONFLICT_KINDS)
            ->count();

        $pesanGagal = IncomingMessage::query()
            ->where('status', MessageStatus::Gagal->value)
            ->count();

        return [
            'menunggu_konfirmasi' => (int) $menunggu,
            'belum_sepakat' => (int) $belumSepakat,
            'bentrok' => (int) $bentrok,
            'pesan_gagal' => (int) $pesanGagal,
            'total' => (int) ($menunggu + $belumSepakat + $bentrok + $pesanGagal),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleRow(Schedule $schedule, string $reason, string $status): array
    {
        $source = $schedule->parse_result_id !== null ? 'bot' : 'web';
        $detailParts = array_values(array_filter([
            $schedule->problem,
            $schedule->location,
        ], static fn (?string $value): bool => $value !== null && trim($value) !== ''));

        return [
            'key' => 'schedule-'.$schedule->id,
            'type' => 'schedule',
            'id' => (int) $schedule->id,
            'code' => $schedule->code,
            'reason' => $reason,
            'title' => $reason,
            'detail' => $detailParts !== [] ? implode(' · ', $detailParts) : 'Jadwal '.$schedule->code,
            'client_name' => $schedule->client?->name,
            'source' => $source,
            'source_label' => $source === 'bot' ? 'Telegram' : 'Web',
            'time' => $schedule->starts_at?->toIso8601String()
                ?? $schedule->parseResult?->created_at?->toIso8601String(),
            'status' => $status,
            'status_label' => $status === 'belum_sepakat' ? 'Belum sepakat' : 'Menunggu konfirmasi',
            'version' => (int) $schedule->version,
            'can_confirm' => $status === 'menunggu_konfirmasi',
            'can_edit' => true,
            'can_delete' => true,
            'edit' => $this->scheduleEdit($schedule),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseRow(Expense $expense, string $reason, string $status): array
    {
        $source = $expense->parse_result_id !== null ? 'bot' : 'web';
        $amount = 'Rp '.number_format((int) $expense->amount, 0, ',', '.');
        $category = $expense->category?->name;
        $detail = implode(' · ', array_values(array_filter([
            $amount,
            $expense->item_name,
            $category,
        ], static fn (?string $value): bool => $value !== null && trim($value) !== '')));

        return [
            'key' => 'expense-'.$expense->id,
            'type' => 'expense',
            'id' => (int) $expense->id,
            'code' => $expense->code,
            'reason' => $reason,
            'title' => $reason,
            'detail' => $detail,
            'client_name' => $expense->client?->name,
            'source' => $source,
            'source_label' => $source === 'bot' ? 'Telegram' : 'Web',
            'time' => $expense->created_at?->toIso8601String()
                ?? $expense->spent_on?->toIso8601String(),
            'status' => $status,
            'status_label' => 'Menunggu konfirmasi',
            'version' => (int) $expense->version,
            'can_confirm' => $status === 'menunggu_konfirmasi',
            'can_edit' => true,
            'can_delete' => true,
            'edit' => $this->expenseEdit($expense),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleEdit(Schedule $schedule): array
    {
        $startsAt = $schedule->starts_at !== null ? Wib::fromUtc($schedule->starts_at) : null;

        return [
            'id' => (int) $schedule->id,
            'code' => $schedule->code,
            'client_id' => (int) $schedule->client_id,
            'contact_id' => $schedule->contact_id !== null ? (int) $schedule->contact_id : null,
            'job_type' => $schedule->job_type->value,
            'date' => $startsAt?->toDateString() ?? '',
            'start_time' => $startsAt?->format('H:i') ?? '',
            'duration_min' => (int) $schedule->duration_min,
            'time_exact' => (bool) $schedule->time_exact,
            'window' => $this->windowFor($schedule),
            'location' => $schedule->location,
            'problem' => $schedule->problem,
            'status' => $schedule->status->value,
            'reminder_enabled' => (bool) $schedule->reminder_enabled,
            'version' => (int) $schedule->version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseEdit(Expense $expense): array
    {
        return [
            'id' => (int) $expense->id,
            'code' => $expense->code,
            'category_id' => (int) $expense->category_id,
            'amount' => (int) $expense->amount,
            'spent_on' => $expense->spent_on?->toDateString(),
            'item_name' => $expense->item_name,
            'supplier' => $expense->supplier,
            'notes' => $expense->notes,
            'status' => $expense->status?->value ?? (string) $expense->status,
            'paid_on' => $expense->paid_on?->toDateString(),
            'client_id' => $expense->client_id !== null ? (int) $expense->client_id : null,
            'schedule_id' => $expense->schedule_id !== null ? (int) $expense->schedule_id : null,
            'version' => (int) $expense->version,
        ];
    }

    private function windowFor(Schedule $schedule): ?string
    {
        if ($schedule->starts_at === null || $schedule->window_end === null) {
            return null;
        }

        $windows = (array) Settings::get('schedule.windows');
        $start = Wib::fromUtc($schedule->starts_at)->format('H:i');
        $end = Wib::fromUtc($schedule->window_end)->format('H:i');

        foreach ($windows as $key => $range) {
            if (is_array($range) && ($range[0] ?? null) === $start && ($range[1] ?? null) === $end) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function conflictRow(ConflictCase $case): array
    {
        $kind = $case->kind->value;
        $label = self::CONFLICT_LABELS[$kind] ?? $kind;
        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $options = [];
        $default = $case->getAttribute('default_option');
        $rawOptions = $case->getAttribute('options');
        $rawOptions = is_array($rawOptions) ? $rawOptions : [];

        foreach ($rawOptions as $value => $optionLabel) {
            $warning = null;

            if ($kind === 'K2' && $value === 'C') {
                $warning = 'Peringatan: opsi ini menimpa hasil edit manual dan tidak disarankan.';
            }

            $options[] = [
                'value' => (string) $value,
                'label' => (string) $optionLabel,
                'is_default' => (string) $value === (string) $default,
                'warning' => $warning,
            ];
        }

        $source = $case->parse_result_id !== null ? 'bot' : 'web';
        $comparison = $this->comparisonFor($case, $proposed);

        return [
            'key' => 'conflict-'.$case->id,
            'type' => 'conflict',
            'id' => (int) $case->id,
            'conflict_case_id' => (int) $case->id,
            'code' => $kind,
            'kind' => $kind,
            'kind_label' => $label,
            'reason' => 'Bentrok '.$kind.': '.$label,
            'title' => 'Bentrok '.$kind,
            'detail' => $label,
            'entry_type' => $case->entry_type->value,
            'entry_id' => $case->entry_id,
            'client_name' => $this->clientNameForConflict($case, $proposed),
            'source' => $source,
            'source_label' => $source === 'bot' ? 'Telegram' : 'Web',
            'time' => $case->created_at?->toIso8601String(),
            'status' => 'bentrok',
            'status_label' => 'Bentrok',
            'default_option' => $default !== null ? (string) $default : null,
            'options' => $options,
            'comparison' => $comparison,
            'has_replay' => $comparison['replay'] !== null,
            'can_confirm' => false,
            'can_edit' => false,
            'can_delete' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return array{rows: list<array{label: string, old: string, new: string, changed: bool}>, replay: array<string, mixed>|null}
     */
    private function comparisonFor(ConflictCase $case, array $proposed): array
    {
        $kind = $case->kind->value;

        if ($kind === 'K2') {
            return $this->k2Comparison($case, $proposed);
        }

        if ($kind === 'K5') {
            $primary = Client::query()->find((int) ($proposed['primary_id'] ?? 0));
            $duplicate = Client::query()->find((int) ($proposed['duplicate_id'] ?? 0));

            return $this->comparison([
                $this->diffRow('Klien', $primary?->name ?? '-', $duplicate?->name ?? '-'),
            ]);
        }

        if ($kind === 'K1' || $kind === 'K6') {
            return $this->entryDiffComparison($case, $proposed);
        }

        if ($kind === 'K7') {
            $code = is_string($proposed['entry_code'] ?? null) ? $proposed['entry_code'] : '-';
            $duplicateId = (int) ($proposed['duplicate_message_id'] ?? 0);
            $message = (int) ($proposed['duplicate_update_id'] ?? 0);

            return $this->comparison([
                $this->diffRow('Kode entri lama', $code, '-'),
                $this->diffRow('Pesan duplikat', '-', $duplicateId > 0 ? 'Pesan #'.$duplicateId : ($message > 0 ? 'Update #'.$message : 'Pesan baru')),
            ]);
        }

        if ($kind === 'K8') {
            $invoiceId = (int) ($proposed['invoice_id'] ?? 0);
            $invoice = $invoiceId > 0
                ? DB::table('documents')->where('id', $invoiceId)->value('number')
                : null;
            $amount = (int) ($proposed['amount'] ?? 0);

            return $this->comparison([
                $this->diffRow('Invoice', '-', is_string($invoice) && $invoice !== '' ? $invoice : '#'.$invoiceId),
                $this->diffRow('Nominal', '-', 'Rp '.number_format($amount, 0, ',', '.')),
                $this->diffRow('Tanggal bayar', '-', (string) ($proposed['paid_on'] ?? '-')),
                $this->diffRow('Metode', '-', (string) ($proposed['method'] ?? '-')),
                $this->diffRow('Catatan', '-', (string) ($proposed['notes'] ?? '-')),
            ]);
        }

        if ($kind === 'K9') {
            $paymentId = (int) ($proposed['payment_id'] ?? 0);
            $payment = $paymentId > 0
                ? DB::table('payments')->where('id', $paymentId)->first(['amount', 'paid_on', 'method', 'notes'])
                : null;
            $oldSummary = $payment !== null
                ? 'Rp '.number_format((int) $payment->amount, 0, ',', '.').' · '.$payment->paid_on.' · '.$payment->method
                : '#'.$paymentId;
            $candidates = is_array($proposed['candidates'] ?? null) ? $proposed['candidates'] : [];
            $candidateSummary = $candidates === []
                ? '-'
                : implode(', ', array_map(static function (mixed $candidate): string {
                    if (! is_array($candidate)) {
                        return '#'.(int) $candidate;
                    }

                    $id = (int) ($candidate['id'] ?? $candidate['payment_id'] ?? 0);
                    $amount = isset($candidate['amount']) ? 'Rp '.number_format((int) $candidate['amount'], 0, ',', '.') : null;

                    return trim('#'.$id.($amount !== null ? ' '.$amount : ''));
                }, $candidates));

            return $this->comparison([
                $this->diffRow('Pembayaran tercatat', $oldSummary, '-'),
                $this->diffRow('Kandidat mirip', '-', $candidateSummary),
            ]);
        }

        if ($kind === 'K11') {
            $documentId = (int) ($proposed['document_id'] ?? 0);
            $document = $documentId > 0 ? Document::query()->find($documentId) : null;
            $old = $document !== null
                ? trim(($document->number ?? '#'.$documentId).' · '.$document->status)
                : '#'.$documentId;

            return $this->comparison([
                $this->diffRow('Dokumen', $old, 'Buka kunci / ganti dokumen'),
                $this->diffRow('Alasan', '-', (string) ($proposed['reason'] ?? '-')),
            ]);
        }

        return $this->comparison($this->genericProposedRows($proposed));
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return array{rows: list<array{label: string, old: string, new: string, changed: bool}>, replay: array<string, mixed>|null}
     */
    private function k2Comparison(ConflictCase $case, array $proposed): array
    {
        $diff = is_array($proposed['diff'] ?? null) ? $proposed['diff'] : [];
        $entryId = $proposed['candidate_id'] ?? $case->entry_id;
        $entryType = (string) ($proposed['entry_type'] ?? $case->entry_type->value);
        $messageId = null;

        if ($case->parse_result_id !== null) {
            $messageId = DB::table('parse_results')->where('id', (int) $case->parse_result_id)->value('message_id');
        }

        $replay = [
            'entry_id' => $entryId !== null ? (int) $entryId : null,
            'entry_type' => $entryType,
            'entry_version' => isset($proposed['entry_version']) ? (int) $proposed['entry_version'] : null,
            'parse_result_id' => $case->parse_result_id !== null
                ? (int) $case->parse_result_id
                : (isset($proposed['parse_result_id']) ? (int) $proposed['parse_result_id'] : null),
            'payload_hash' => is_string($proposed['payload_hash'] ?? null) ? $proposed['payload_hash'] : null,
            'diff' => $diff,
            'expires_at' => is_string($proposed['expires_at'] ?? null) ? $proposed['expires_at'] : null,
            'type_changed' => false,
            'conflict_case_id' => (int) $case->id,
            'pesan_masuk_id' => $messageId !== null ? (int) $messageId : null,
        ];

        $rows = [];

        foreach ($diff as $column => $change) {
            if (! is_array($change)) {
                continue;
            }

            $rows[] = [
                'label' => (string) ($change['label'] ?? $column),
                'old' => (string) ($change['old'] ?? '-'),
                'new' => (string) ($change['new'] ?? '-'),
                'changed' => true,
            ];
        }

        return [
            'rows' => $rows,
            'replay' => $replay,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return array{rows: list<array{label: string, old: string, new: string, changed: bool}>, replay: array<string, mixed>|null}
     */
    private function entryDiffComparison(ConflictCase $case, array $proposed): array
    {
        $type = EntryType::tryFrom((string) ($proposed['entry_type'] ?? $case->entry_type->value));
        $old = is_array($proposed['old'] ?? null) ? $proposed['old'] : [];
        $draft = is_array($proposed['new'] ?? null) ? $proposed['new'] : [];

        if ($type === null || ! in_array($type, [EntryType::Schedule, EntryType::Expense], true) || $draft === []) {
            return $this->comparison($this->genericProposedRows($proposed));
        }

        $candidateId = (int) ($proposed['candidate_id'] ?? $case->entry_id ?? 0);
        $oldModel = match ($type) {
            EntryType::Schedule => $candidateId > 0 ? Schedule::withTrashed()->find($candidateId) : null,
            EntryType::Expense => $candidateId > 0 ? Expense::withTrashed()->find($candidateId) : null,
        };

        $changes = $this->mapper->changes($type, $draft, $oldModel);
        $diff = $this->mapper->diff($type, $old, $changes);
        $rows = [];

        foreach ($diff->toArray() as $column => $change) {
            $rows[] = [
                'label' => (string) ($change['label'] ?? $column),
                'old' => (string) ($change['old'] ?? '-'),
                'new' => (string) ($change['new'] ?? '-'),
                'changed' => true,
            ];
        }

        if ($rows === []) {
            foreach ($old as $column => $value) {
                if (! is_string($column)) {
                    continue;
                }

                $rows[] = $this->diffRow(
                    $this->mapper->label($type, $column),
                    $this->mapper->display($type, $column, $value),
                    $this->mapper->display($type, $column, $changes[$column] ?? $value),
                );
            }
        }

        return $this->comparison($rows);
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return list<array{label: string, old: string, new: string, changed: bool}>
     */
    private function genericProposedRows(array $proposed): array
    {
        $old = is_array($proposed['old'] ?? null) ? $proposed['old'] : [];
        $new = is_array($proposed['new'] ?? null) ? $proposed['new'] : [];
        $rows = [];
        $keys = array_values(array_unique(array_merge(array_keys($old), array_keys($new))));

        foreach ($keys as $key) {
            if (! is_string($key)) {
                continue;
            }

            $oldValue = $old[$key] ?? null;
            $newValue = $new[$key] ?? null;
            $rows[] = [
                'label' => $key,
                'old' => $this->stringify($oldValue),
                'new' => $this->stringify($newValue),
                'changed' => $this->stringify($oldValue) !== $this->stringify($newValue),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{label: string, old: string, new: string, changed: bool}>  $rows
     * @return array{rows: list<array{label: string, old: string, new: string, changed: bool}>, replay: array<string, mixed>|null}
     */
    private function comparison(array $rows): array
    {
        return [
            'rows' => $rows,
            'replay' => null,
        ];
    }

    /**
     * @return array{label: string, old: string, new: string, changed: bool}
     */
    private function diffRow(string $label, string $old, string $new): array
    {
        $old = $old !== '' ? $old : '-';
        $new = $new !== '' ? $new : '-';

        return [
            'label' => $label,
            'old' => $old,
            'new' => $new,
            'changed' => $old !== $new,
        ];
    }

    private function stringify(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        if (is_bool($value)) {
            return $value ? 'Ya' : 'Tidak';
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : '-';
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $proposed
     */
    private function clientNameForConflict(ConflictCase $case, array $proposed): ?string
    {
        $clientId = match ($case->kind->value) {
            'K5' => $proposed['primary_id'] ?? $case->entry_id,
            'K1' => $proposed['old']['client_id'] ?? null,
            'K6' => $proposed['old']['client_id'] ?? null,
            'K2' => null,
            default => null,
        };

        if ($clientId === null || (int) $clientId < 1) {
            return null;
        }

        $name = Client::query()->whereKey((int) $clientId)->value('name');

        return is_string($name) ? $name : null;
    }

    private function timestamp(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        try {
            return CarbonImmutable::parse((string) $value)->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }
}

<?php

namespace App\Http\Controllers\Web;

use App\Enums\ExpenseStatus;
use App\Enums\MessageStatus;
use App\Enums\ScheduleStatus;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewActionRequest;
use App\Models\Client;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Policies\ReviewPolicy;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Entries\ReferencedEntryGuard;
use App\Services\Expenses\ExpenseService;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Decision\Decision;
use App\Services\Replay\ReplayService;
use App\Services\Review\ReviewQueue;
use App\Services\Schedules\ScheduleConflictException;
use App\Services\Schedules\ScheduleService;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class ReviewController extends Controller
{
    private const SESSION_KEY = 'replay.preview';

    /**
     * @var list<string>
     */
    private const TABS = ['menunggu_konfirmasi', 'belum_sepakat', 'bentrok', 'pesan_gagal'];

    private const STALE_MESSAGE = 'Data sudah berubah. Muat ulang halaman lalu coba lagi.';

    public function __construct(
        private readonly ReviewQueue $queue,
        private readonly ScheduleService $schedules,
        private readonly ExpenseService $expenses,
        private readonly EntryWriter $entries,
        private readonly AuditLogger $audit,
        private readonly ReferencedEntryGuard $guard,
        private readonly ConflictCaseService $conflicts,
        private readonly ReplayService $replay,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ReviewPolicy::class);

        $tab = (string) $request->query('tab', 'menunggu_konfirmasi');

        if (! in_array($tab, self::TABS, true)) {
            $tab = 'menunggu_konfirmasi';
        }

        $rows = match ($tab) {
            'belum_sepakat' => $this->queue->belumSepakat(),
            'bentrok' => $this->queue->bentrok(),
            'pesan_gagal' => $this->queue->pesanGagal(),
            default => $this->queue->menungguKonfirmasi(),
        };

        $replayPreview = $request->session()->get('replay_preview');

        return Inertia::render('Review/Index', [
            'tab' => $tab,
            'rows' => $rows,
            'counts' => $this->queue->counts(),
            'replayPreview' => is_array($replayPreview) ? $replayPreview : null,
            'clients' => $this->clientOptions(),
            'categories' => $this->categoryOptions(),
            'schedules' => $this->scheduleOptions(),
            'windows' => $this->windowOptions(),
        ]);
    }

    public function confirm(ReviewActionRequest $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('confirm', ReviewPolicy::class);

        $version = (int) $request->validated('version');

        if ($type === 'schedule') {
            $schedule = Schedule::query()->find($id);

            if (! $schedule instanceof Schedule || $schedule->status !== ScheduleStatus::MenungguKonfirmasi) {
                return $this->stale();
            }

            $newStatus = $schedule->time_exact ? ScheduleStatus::Terjadwal : ScheduleStatus::Tentatif;

            try {
                $this->entries->update(
                    $schedule,
                    $version,
                    ['status' => $newStatus->value],
                    (string) $request->user()->email,
                    'admin',
                );
            } catch (VersionMismatchException) {
                return $this->stale();
            }

            return back()->with('status', "Jadwal {$schedule->code} dikonfirmasi.");
        }

        if ($type === 'expense') {
            $expense = Expense::query()->find($id);

            if (! $expense instanceof Expense || $expense->status !== ExpenseStatus::MenungguKonfirmasi) {
                return $this->stale();
            }

            try {
                $this->entries->update(
                    $expense,
                    $version,
                    [
                        'status' => ExpenseStatus::SudahDibayar->value,
                        'paid_on' => $expense->paid_on?->toDateString() ?? Wib::today()->toDateString(),
                    ],
                    (string) $request->user()->email,
                    'admin',
                );
            } catch (VersionMismatchException) {
                return $this->stale();
            }

            return back()->with('status', "Pengeluaran {$expense->code} dikonfirmasi.");
        }

        abort(404);
    }

    public function update(ReviewActionRequest $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('update', ReviewPolicy::class);

        $validated = $request->validated();
        $version = (int) $validated['version'];

        if ($type === 'schedule') {
            $schedule = Schedule::query()->find($id);

            if (! $schedule instanceof Schedule || ! in_array($schedule->status, [ScheduleStatus::MenungguKonfirmasi, ScheduleStatus::BelumSepakat], true)) {
                return $this->stale();
            }

            $data = $this->scheduleUpdateData($schedule, $validated);

            try {
                $result = $this->schedules->update($schedule, $data, $request->user(), false);
            } catch (VersionMismatchException) {
                return $this->stale();
            } catch (ScheduleConflictException $exception) {
                return back()
                    ->withErrors(['conflict' => $exception->getMessage()])
                    ->withInput()
                    ->setStatusCode(409);
            }

            return back()->with('status', "Jadwal {$result['schedule']->code} diperbarui.");
        }

        if ($type === 'expense') {
            $expense = Expense::query()->find($id);

            if (! $expense instanceof Expense || $expense->status !== ExpenseStatus::MenungguKonfirmasi) {
                return $this->stale();
            }

            $category = ExpenseCategory::query()->find((int) $validated['category_id']);

            if ($category === null) {
                throw ValidationException::withMessages(['category_id' => 'Kategori tidak ditemukan.']);
            }

            $status = (string) ($validated['status'] ?? $expense->status->value);

            if (! in_array($status, ['sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'], true)) {
                $status = ExpenseStatus::MenungguKonfirmasi->value;
            }

            $paidOn = in_array($status, ['belum_dibayar', 'menunggu_konfirmasi'], true)
                ? null
                : ($validated['paid_on'] ?? $expense->paid_on?->toDateString() ?? Wib::today()->toDateString());

            $changes = [
                'category_id' => (int) $category->id,
                'client_id' => $this->nullableId($validated['client_id'] ?? null),
                'schedule_id' => $this->nullableId($validated['schedule_id'] ?? null),
                'amount' => (int) $validated['amount'],
                'spent_on' => (string) $validated['spent_on'],
                'item_name' => $this->nullableString($validated['item_name'] ?? null),
                'supplier' => $this->nullableString($validated['supplier'] ?? null),
                'notes' => $this->nullableString($validated['notes'] ?? null),
                'status' => $status,
                'paid_on' => $paidOn,
            ];

            $this->guard->assertLinkedFieldsMutable($expense, $changes);

            try {
                $updated = $this->entries->update(
                    $expense,
                    $version,
                    $changes,
                    (string) $request->user()->email,
                    'admin',
                );
            } catch (VersionMismatchException) {
                return $this->stale();
            }

            return back()->with('status', "Pengeluaran {$updated->code} diperbarui.");
        }

        abort(404);
    }

    public function destroy(ReviewActionRequest $request, string $type, int $id): RedirectResponse
    {
        Gate::authorize('delete', ReviewPolicy::class);

        $validated = $request->validated();
        $version = (int) $validated['version'];
        $reason = $this->nullableString($validated['reason'] ?? null);

        if ($type === 'schedule') {
            $schedule = Schedule::query()->find($id);

            if (! $schedule instanceof Schedule || ! in_array($schedule->status, [ScheduleStatus::MenungguKonfirmasi, ScheduleStatus::BelumSepakat], true)) {
                return $this->stale();
            }

            $deleted = DB::transaction(function () use ($schedule, $version, $reason, $request): ?Schedule {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                /** @var Schedule|null $locked */
                $locked = Schedule::query()->whereKey($schedule->id)->lockForUpdate()->first();

                if (! $locked instanceof Schedule || (int) $locked->version !== $version) {
                    return null;
                }

                $before = [
                    'code' => $locked->code,
                    'status' => $locked->status->value,
                    'client_id' => (int) $locked->client_id,
                ];

                $locked->deleted_at = CarbonImmutable::now('UTC');
                $locked->version = $version + 1;
                $locked->save();

                $this->audit->log(
                    (string) $request->user()->email,
                    'schedule.deleted',
                    [
                        'reason' => $reason,
                        'before' => $before,
                        'deleted_at' => $locked->deleted_at?->toIso8601String(),
                    ],
                    'schedule',
                    (int) $locked->id,
                );

                return $locked;
            });

            if (! $deleted instanceof Schedule) {
                return $this->stale();
            }

            return back()->with('status', "Jadwal {$deleted->code} dihapus.");
        }

        if ($type === 'expense') {
            $expense = Expense::query()->find($id);

            if (! $expense instanceof Expense || $expense->status !== ExpenseStatus::MenungguKonfirmasi) {
                return $this->stale();
            }

            $deleted = DB::transaction(function () use ($expense, $version, $reason, $request): ?Expense {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                /** @var Expense|null $locked */
                $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->first();

                if (
                    ! $locked instanceof Expense
                    || $locked->status !== ExpenseStatus::MenungguKonfirmasi
                    || (int) $locked->version !== $version
                ) {
                    return null;
                }

                $this->expenses->deleteExpense($locked, $request->user(), $reason);

                return $locked;
            });

            if (! $deleted instanceof Expense) {
                return $this->stale();
            }

            return back()->with('status', "Pengeluaran {$deleted->code} dihapus.");
        }

        abort(404);
    }

    public function replay(ReviewActionRequest $request, int $messageId): RedirectResponse
    {
        Gate::authorize('replay', ReviewPolicy::class);

        if ($messageId < 1) {
            return back()->withErrors(['replay' => 'Pesan masuk tidak ditemukan.']);
        }

        try {
            $result = $this->replay->replayFailedMessage($messageId, (string) $request->user()->email);
        } catch (ReplayUnavailableException|StaleReplayPreviewException|AiUnavailableException|InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($result === null) {
            $lastError = IncomingMessage::query()->whereKey($messageId)->value('last_error');

            return back()->with(
                'error',
                $lastError === 'ai_unavailable'
                    ? 'AI sedang tidak tersedia; tidak ada perubahan.'
                    : 'hasil proses ulang tidak valid; ubah manual',
            );
        }

        if ($result instanceof Decision) {
            $request->session()->forget(self::SESSION_KEY);

            return back()->with(
                'status',
                $result->needsQuestion()
                    ? 'Pesan masih ambigu; konfirmasi dikirim lewat bot.'
                    : 'tidak ada perubahan.',
            );
        }

        if (! $result->typeChanged && $result->diff->isEmpty()) {
            $this->replay->discard($result);
            $request->session()->forget(self::SESSION_KEY);

            return back()->with('status', 'tidak ada perubahan.');
        }

        $payload = $result->toArray();
        $request->session()->put(self::SESSION_KEY, $payload);

        return back()
            ->with('status', 'Pratinjau proses ulang siap dikonfirmasi.')
            ->with('replay_preview', $payload);
    }

    public function ignoreMessage(ReviewActionRequest $request, int $messageId): RedirectResponse
    {
        Gate::authorize('ignore', ReviewPolicy::class);

        $validated = $request->validated();
        $reason = $this->nullableString($validated['reason'] ?? null);

        $ignored = DB::transaction(function () use ($messageId, $reason, $request): ?IncomingMessage {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            /** @var IncomingMessage|null $message */
            $message = IncomingMessage::query()->whereKey($messageId)->lockForUpdate()->first();

            if (! $message instanceof IncomingMessage || $message->status !== MessageStatus::Gagal) {
                return null;
            }

            $beforeError = $message->last_error;

            DB::table('pesan_masuk')
                ->where('id', $messageId)
                ->update([
                    'status' => MessageStatus::Dilewati->value,
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'lease_until' => null,
                    'raw_text' => null,
                    'callback_data' => null,
                ]);

            $this->audit->log(
                (string) $request->user()->email,
                'message.ignored',
                [
                    'message_id' => $messageId,
                    'before_status' => MessageStatus::Gagal->value,
                    'last_error' => $beforeError,
                    'reason' => $reason,
                    'raw_text_deleted' => true,
                ],
                'message',
                $messageId,
            );

            Cache::forget('replay:failed:'.$messageId);

            return $message;
        });

        if (! $ignored instanceof IncomingMessage) {
            return $this->stale();
        }

        return back()->with('status', 'Pesan diabaikan dan pesan aslinya dihapus.');
    }

    public function resolveConflict(ReviewActionRequest $request, ConflictCase $conflictCase): RedirectResponse
    {
        Gate::authorize('resolveConflict', ReviewPolicy::class);

        $validated = $request->validated();

        try {
            $this->conflicts->resolve(
                (int) $conflictCase->id,
                (string) $validated['option'],
                $request->user(),
                $validated['note'] ?? null,
            );
        } catch (ConflictAlreadyResolvedException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['option' => $exception->getMessage()])
                ->withInput();
        }

        return back()->with('status', 'Kasus bentrok diselesaikan.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function scheduleUpdateData(Schedule $schedule, array $validated): array
    {
        $startsAt = $schedule->starts_at !== null ? Wib::fromUtc($schedule->starts_at) : null;
        $currentStatus = $schedule->status->value;
        $timeExact = array_key_exists('time_exact', $validated)
            ? filter_var($validated['time_exact'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true
            : (bool) $schedule->time_exact;
        $requestedStatus = isset($validated['status']) && $validated['status'] !== null
            ? (string) $validated['status']
            : null;

        if ($currentStatus === ScheduleStatus::BelumSepakat->value) {
            $status = $requestedStatus !== null && $requestedStatus !== ScheduleStatus::BelumSepakat->value
                ? $requestedStatus
                : ($timeExact ? ScheduleStatus::Terjadwal->value : ScheduleStatus::Tentatif->value);
        } else {
            $status = $requestedStatus ?? $currentStatus;
        }

        return [
            'client_id' => (int) $validated['client_id'],
            'contact_id' => $validated['contact_id'] ?? ($schedule->contact_id !== null ? (int) $schedule->contact_id : null),
            'job_type' => (string) $validated['job_type'],
            'date' => (string) $validated['date'],
            'start_time' => (string) $validated['start_time'],
            'duration_min' => (int) $validated['duration_min'],
            'time_exact' => $timeExact,
            'window' => $validated['window'] ?? $this->windowFor($schedule),
            'location' => $validated['location'] ?? $schedule->location,
            'problem' => $validated['problem'] ?? $schedule->problem,
            'status' => $status,
            'reminder_enabled' => array_key_exists('reminder_enabled', $validated)
                ? (bool) $validated['reminder_enabled']
                : (bool) $schedule->reminder_enabled,
            'version' => (int) $validated['version'],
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

    private function stale(): RedirectResponse
    {
        return back()
            ->withErrors(['version' => self::STALE_MESSAGE])
            ->withInput()
            ->setStatusCode(409);
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function clientOptions(): array
    {
        return Client::query()
            ->with(['contacts:id,name,phone'])
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->orderBy('name')
            ->get()
            ->map(fn (Client $client): array => [
                'id' => (int) $client->id,
                'name' => $client->name,
                'contacts' => $client->contacts
                    ->map(fn ($contact): array => [
                        'id' => (int) $contact->id,
                        'name' => (string) $contact->name,
                        'phone' => $contact->phone,
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, is_active: bool}>
     */
    private function categoryOptions(): array
    {
        return ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (ExpenseCategory $category): array => [
                'id' => (int) $category->id,
                'name' => $category->name,
                'is_active' => true,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scheduleOptions(): array
    {
        return Schedule::query()
            ->whereNull('deleted_at')
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Schedule $schedule): array => [
                'id' => (int) $schedule->id,
                'client_id' => (int) $schedule->client_id,
                'code' => $schedule->code,
                'starts_at' => $schedule->starts_at?->toIso8601String(),
                'status' => $schedule->status?->value ?? (string) $schedule->status,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function windowOptions(): array
    {
        $windows = (array) Settings::get('schedule.windows');
        $labels = ['pagi' => 'Pagi', 'siang' => 'Siang', 'sore' => 'Sore', 'malam' => 'Malam'];
        $options = [];

        foreach ($labels as $key => $label) {
            if (! isset($windows[$key]) || ! is_array($windows[$key])) {
                continue;
            }

            [$start, $end] = $windows[$key];

            $options[] = [
                'value' => $key,
                'label' => $label,
                'start' => (string) $start,
                'end' => (string) $end,
                'range' => str_replace(':', '.', (string) $start).' - '.str_replace(':', '.', (string) $end),
            ];
        }

        return $options;
    }
}

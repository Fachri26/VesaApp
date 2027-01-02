<?php

namespace App\Http\Controllers\Web;

use App\Enums\ScheduleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreScheduleRequest;
use App\Http\Requests\UpdateScheduleRequest;
use App\Models\Client;
use App\Models\Schedule;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\ScheduleText;
use App\Services\Schedules\ClientMessageBuilder;
use App\Services\Schedules\ConflictDetector;
use App\Services\Schedules\ScheduleConflictException;
use App\Services\Schedules\ScheduleService;
use App\Services\Settings\Settings;
use App\Support\PortalTokenPresenter;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ScheduleController extends Controller
{
    public function __construct(
        private readonly ScheduleService $schedules,
        private readonly ConflictDetector $detector,
        private readonly ClientMessageBuilder $messages,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Schedule::class);

        $view = (string) $request->query('view', 'minggu');

        if (! in_array($view, ['bulan', 'minggu', 'hari', 'agenda'], true)) {
            $view = 'minggu';
        }

        $date = $this->dateParam($request->query('date')) ?? Wib::today()->toDateString();
        $showCancelled = $request->boolean('show_cancelled');
        $selectedId = is_numeric($request->query('selected')) ? (int) $request->query('selected') : null;

        $query = Schedule::query()->with(['client:id,name,address', 'contact:id,name,phone']);

        if ($showCancelled) {
            $query->withTrashed();
        } else {
            $query->whereNull('deleted_at')->where('status', '!=', ScheduleStatus::Dibatalkan->value);
        }

        $models = $query->orderBy('starts_at')->orderBy('id')->get();
        $conflictMap = $this->detector->conflictMap($models);
        $history = $this->historyFor($models);
        $portalTokens = PortalTokenPresenter::activeForSchedules(
            $models->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
        );
        $rows = $models->map(function (Schedule $schedule) use ($conflictMap, $history, $portalTokens): array {
            return $this->scheduleProps(
                $schedule,
                $conflictMap[(int) $schedule->id] ?? [],
                $history[(int) $schedule->id] ?? [],
                $portalTokens[(int) $schedule->id] ?? [],
            );
        })->all();

        return Inertia::render('Schedules/Index', [
            'filters' => [
                'view' => $view,
                'date' => $date,
                'show_cancelled' => $showCancelled,
                'selected' => $selectedId,
                'view_explicit' => $request->query->has('view'),
            ],
            'schedules' => $rows,
            'today' => Wib::today()->toDateString(),
            'conflictOption' => $this->schedules->conflictMode(),
            'visitHours' => (array) Settings::get('schedule.visit_hours'),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Schedule::class);

        $defaults = [
            'date' => $this->dateParam($request->query('date')) ?? Wib::today()->toDateString(),
            'start_time' => $this->timeParam($request->query('start_time')) ?? '08:00',
            'duration_min' => max(1, (int) Settings::get('schedule.duration_default_min')),
            'status' => 'terjadwal',
            'time_exact' => true,
            'reminder_enabled' => true,
        ];

        return Inertia::render('Schedules/ScheduleForm', [
            'schedule' => null,
            'clients' => $this->clientOptions(),
            'windows' => $this->windowOptions(),
            'defaults' => $defaults,
            'conflictOption' => $this->schedules->conflictMode(),
            'schedules' => $this->previewSchedules(null),
        ]);
    }

    public function store(StoreScheduleRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->schedules->create(
                $validated,
                $request->user(),
                $request->boolean('confirm_overlap'),
            );
        } catch (ScheduleConflictException $exception) {
            return back()
                ->withErrors(['conflict' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(409);
        }

        $schedule = $result['schedule'];
        $message = "Jadwal {$schedule->code} berhasil disimpan.";
        $warning = $this->conflictWarning($result['conflicts']);

        Inertia::flash('status', $message);

        if ($warning !== null) {
            Inertia::flash('warning', $warning);
        }

        $redirect = redirect()->route('schedules.index', [
            'date' => $this->scheduleDate($schedule),
            'selected' => (int) $schedule->id,
        ])->with('status', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function edit(Schedule $schedule): Response
    {
        Gate::authorize('update', $schedule);

        $schedule->load(['client:id,name,address', 'contact:id,name,phone']);
        $startsAt = $schedule->starts_at !== null ? Wib::fromUtc($schedule->starts_at) : null;

        return Inertia::render('Schedules/ScheduleForm', [
            'schedule' => [
                'id' => (int) $schedule->id,
                'code' => $schedule->code,
                'client_id' => (int) $schedule->client_id,
                'contact_id' => $schedule->contact_id !== null ? (int) $schedule->contact_id : null,
                'job_type' => $schedule->job_type->value,
                'date' => $startsAt?->toDateString() ?? Wib::today()->toDateString(),
                'start_time' => $startsAt?->format('H:i') ?? '08:00',
                'duration_min' => (int) $schedule->duration_min,
                'time_exact' => (bool) $schedule->time_exact,
                'window' => $this->windowFor($schedule),
                'location' => $schedule->location,
                'problem' => $schedule->problem,
                'status' => $schedule->status->value,
                'reminder_enabled' => (bool) $schedule->reminder_enabled,
                'version' => (int) $schedule->version,
            ],
            'clients' => $this->clientOptions($schedule->client_id),
            'windows' => $this->windowOptions(),
            'defaults' => [
                'date' => Wib::today()->toDateString(),
                'start_time' => '08:00',
                'duration_min' => max(1, (int) Settings::get('schedule.duration_default_min')),
                'status' => 'terjadwal',
                'time_exact' => true,
                'reminder_enabled' => true,
            ],
            'conflictOption' => $this->schedules->conflictMode(),
            'schedules' => $this->previewSchedules((int) $schedule->id),
        ]);
    }

    public function update(UpdateScheduleRequest $request, Schedule $schedule): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->schedules->update(
                $schedule,
                $validated,
                $request->user(),
                $request->boolean('confirm_overlap'),
            );
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data jadwal sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->withInput()
                ->setStatusCode(409);
        } catch (ScheduleConflictException $exception) {
            return back()
                ->withErrors(['conflict' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(409);
        }

        $updated = $result['schedule'];
        $message = "Jadwal {$updated->code} berhasil diperbarui.";
        $warning = $this->conflictWarning($result['conflicts']);

        Inertia::flash('status', $message);

        if ($warning !== null) {
            Inertia::flash('warning', $warning);
        }

        $redirect = redirect()->route('schedules.index', [
            'date' => $this->scheduleDate($updated),
            'selected' => (int) $updated->id,
        ])->with('status', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function complete(Request $request, Schedule $schedule): RedirectResponse
    {
        Gate::authorize('complete', $schedule);

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $updated = $this->schedules->complete($schedule, (int) $validated['version'], $request->user());
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data jadwal sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->setStatusCode(409);
        }

        $message = "Jadwal {$updated->code} ditandai selesai.";

        Inertia::flash('status', $message);

        return redirect()
            ->route('schedules.index', [
                'date' => $this->scheduleDate($updated),
                'selected' => (int) $updated->id,
            ])
            ->with('status', $message);
    }

    public function cancel(Request $request, Schedule $schedule): RedirectResponse
    {
        Gate::authorize('cancel', $schedule);

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->schedules->cancel(
                $schedule,
                (int) $validated['version'],
                $validated['reason'] ?? null,
                $request->user(),
            );
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data jadwal sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->setStatusCode(409);
        }

        $message = "Jadwal {$updated->code} dibatalkan.";

        Inertia::flash('status', $message);

        return redirect()
            ->route('schedules.index', [
                'date' => $this->scheduleDate($updated),
            ])
            ->with('status', $message);
    }

    /**
     * @param  list<int>  $conflictIds
     * @param  list<array<string, mixed>>  $history
     * @param  list<array<string, mixed>>  $portalTokens
     * @return array<string, mixed>
     */
    private function scheduleProps(
        Schedule $schedule,
        array $conflictIds,
        array $history,
        array $portalTokens = [],
    ): array {
        $status = $schedule->status->value;
        $jobType = $schedule->job_type->value;

        return [
            'id' => (int) $schedule->id,
            'code' => $schedule->code,
            'client_id' => (int) $schedule->client_id,
            'client_name' => (string) ($schedule->client?->name ?? 'Klien'),
            'client_address' => $schedule->client?->address,
            'contact_id' => $schedule->contact_id !== null ? (int) $schedule->contact_id : null,
            'contact_name' => $schedule->contact?->name,
            'contact_phone' => $schedule->contact?->phone,
            'job_type' => $jobType,
            'job_type_label' => ScheduleText::jobLabel($jobType),
            'starts_at' => $schedule->starts_at?->toIso8601String(),
            'window_end' => $schedule->window_end?->toIso8601String(),
            'duration_min' => (int) $schedule->duration_min,
            'time_exact' => (bool) $schedule->time_exact,
            'location' => $schedule->location,
            'problem' => $schedule->problem,
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'completed_on' => $schedule->completed_on?->toDateString(),
            'version' => (int) $schedule->version,
            'reminder_enabled' => (bool) $schedule->reminder_enabled,
            'deleted_at' => $schedule->deleted_at?->toIso8601String(),
            'is_cancelled' => $schedule->trashed() || $status === ScheduleStatus::Dibatalkan->value,
            'conflict_ids' => $conflictIds,
            'maps_url' => $this->messages->mapsUrl($schedule),
            'whatsapp_message' => $this->messages->whatsappMessage($schedule),
            'history' => $history,
            'portal_tokens' => $portalTokens,
        ];
    }

    /**
     * @param  Collection<int, Schedule>  $schedules
     * @return array<int, list<array<string, mixed>>>
     */
    private function historyFor(Collection $schedules): array
    {
        $ids = $schedules->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        $rows = DB::table('entry_versions')
            ->where('entry_type', 'schedule')
            ->whereIn('entry_id', $ids)
            ->orderByDesc('version')
            ->get(['entry_id', 'version', 'source', 'created_at', 'data']);

        $grouped = [];

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            $grouped[(int) $row->entry_id][] = [
                'version' => (int) $row->version,
                'source' => (string) $row->source,
                'created_at' => $row->created_at !== null
                    ? CarbonImmutable::parse((string) $row->created_at, 'UTC')->toIso8601String()
                    : null,
                'status' => is_array($data) && is_string($data['status'] ?? null) ? $data['status'] : null,
            ];
        }

        return $grouped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function clientOptions(?int $includeId = null): array
    {
        $clients = Client::query()
            ->with(['contacts:id,name,phone'])
            ->where(function ($query) use ($includeId): void {
                $query->where(function ($active): void {
                    $active->whereNull('archived_at')->whereNull('merged_into_id');
                });

                if ($includeId !== null) {
                    $query->orWhere('id', $includeId);
                }
            })
            ->orderBy('name')
            ->get();

        return $clients->map(fn (Client $client): array => [
            'id' => (int) $client->id,
            'name' => $client->name,
            'address' => $client->address,
            'contacts' => $client->contacts
                ->map(fn ($contact): array => [
                    'id' => (int) $contact->id,
                    'name' => (string) $contact->name,
                    'phone' => $contact->phone,
                ])
                ->values()
                ->all(),
        ])->all();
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

    /**
     * @return list<array<string, mixed>>
     */
    private function previewSchedules(?int $excludeId): array
    {
        $query = Schedule::query()
            ->with('client:id,name')
            ->whereNull('deleted_at')
            ->where('status', '!=', ScheduleStatus::Dibatalkan->value)
            ->whereNotNull('starts_at')
            ->orderBy('starts_at');

        if ($excludeId !== null) {
            $query->whereKeyNot($excludeId);
        }

        return $query->get()->map(fn (Schedule $schedule): array => [
            'id' => (int) $schedule->id,
            'code' => $schedule->code,
            'client_name' => (string) ($schedule->client?->name ?? 'Klien'),
            'job_type_label' => ScheduleText::jobLabel($schedule->job_type->value),
            'status' => $schedule->status->value,
            'status_label' => $this->statusLabel($schedule->status->value),
            'starts_at' => $schedule->starts_at?->toIso8601String(),
            'window_end' => $schedule->window_end?->toIso8601String(),
            'duration_min' => (int) $schedule->duration_min,
            'time_exact' => (bool) $schedule->time_exact,
            'is_tentative' => in_array($schedule->status->value, ['tentatif', 'menunggu_konfirmasi'], true),
        ])->all();
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            ScheduleStatus::Terjadwal->value => 'Terjadwal',
            ScheduleStatus::Tentatif->value => 'Tentatif',
            ScheduleStatus::MenungguKonfirmasi->value => 'Menunggu konfirmasi',
            ScheduleStatus::Selesai->value => 'Selesai',
            ScheduleStatus::Dibatalkan->value => 'Dibatalkan',
            ScheduleStatus::BelumSepakat->value => 'Belum sepakat',
            default => ucfirst($status),
        };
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
            if (is_array($range) && $range[0] === $start && $range[1] === $end) {
                return (string) $key;
            }
        }

        return null;
    }

    private function conflictWarning(Collection $conflicts): ?string
    {
        if ($conflicts->isEmpty()) {
            return null;
        }

        $labels = $conflicts->map(function (Schedule $schedule): string {
            $name = (string) ($schedule->client?->name ?? 'Klien');

            return "{$schedule->code} ({$name})";
        })->implode(', ');

        return "Jadwal bentrok dengan {$labels}.";
    }

    private function scheduleDate(Schedule $schedule): string
    {
        return $schedule->starts_at !== null
            ? Wib::fromUtc($schedule->starts_at)->toDateString()
            : Wib::today()->toDateString();
    }

    private function dateParam(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('Y-m-d', $value, Wib::TIMEZONE);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function timeParam(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            return null;
        }

        return $value;
    }
}

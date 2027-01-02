<?php

namespace App\Http\Controllers\Web;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveUnitRequest;
use App\Http\Requests\StoreUnitNoteRequest;
use App\Http\Requests\StoreUnitRequest;
use App\Http\Requests\TransitionUnitRequest;
use App\Models\Client;
use App\Models\Schedule;
use App\Models\Unit;
use App\Models\UnitNote;
use App\Models\UnitStatusLog;
use App\Services\Audit\VersionMismatchException;
use App\Services\Units\UnitChecklist;
use App\Services\Units\UnitNoteService;
use App\Services\Units\UnitService;
use App\Support\PortalTokenPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class UnitController extends Controller
{
    public function __construct(
        private readonly UnitService $units,
        private readonly UnitNoteService $notes,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Unit::class);

        $status = (string) $request->query('status', 'semua');

        if ($status !== 'semua' && ! in_array($status, UnitStatus::values(), true)) {
            $status = 'semua';
        }

        $search = trim((string) $request->query('search', ''));

        $allCounts = Unit::query()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = ['semua' => (int) $allCounts->sum()];

        foreach (UnitStatus::cases() as $case) {
            $counts[$case->value] = (int) ($allCounts[$case->value] ?? 0);
        }

        $query = Unit::query()
            ->with(['client:id,name', 'schedule:id,code'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== 'semua') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(function ($builder) use ($like): void {
                $builder->where('code', 'ilike', $like)
                    ->orWhereHas('client', fn ($client) => $client->where('name', 'ilike', $like));
            });
        }

        $units = $query->get()->map(fn (Unit $unit): array => $this->summary($unit))->all();

        return Inertia::render('Units/Index', [
            'filters' => [
                'status' => $status,
                'search' => $search,
            ],
            'units' => $units,
            'counts' => $counts,
            'statuses' => $this->statusOptions(),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Unit::class);

        $clients = Client::query()
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->orderBy('name')
            ->get(['id', 'name', 'address']);

        $schedules = Schedule::query()
            ->whereNull('deleted_at')
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'code', 'client_id', 'starts_at']);

        $clientId = is_numeric($request->query('client_id')) ? (int) $request->query('client_id') : null;
        $scheduleId = is_numeric($request->query('schedule_id')) ? (int) $request->query('schedule_id') : null;

        if ($clientId !== null && ! $clients->contains('id', $clientId)) {
            $clientId = null;
        }

        if ($scheduleId !== null) {
            $schedule = $schedules->firstWhere('id', $scheduleId);

            if ($schedule === null) {
                $scheduleId = null;
            } elseif ($clientId === null) {
                $clientId = (int) $schedule->client_id;
            }
        }

        return Inertia::render('Units/Create', [
            'clients' => $clients->map(fn (Client $client): array => [
                'id' => (int) $client->id,
                'name' => (string) $client->name,
                'address' => $client->address,
            ])->all(),
            'schedules' => $schedules->map(fn (Schedule $schedule): array => [
                'id' => (int) $schedule->id,
                'code' => (string) $schedule->code,
                'client_id' => (int) $schedule->client_id,
                'starts_at' => $schedule->starts_at?->toIso8601String(),
            ])->all(),
            'defaults' => [
                'client_id' => $clientId,
                'schedule_id' => $scheduleId,
            ],
            'checklistDefault' => UnitChecklist::default(),
        ]);
    }

    public function store(StoreUnitRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $unit = $this->units->create([
                'client_id' => (int) $validated['client_id'],
                'schedule_id' => isset($validated['schedule_id']) && $validated['schedule_id'] !== null
                    ? (int) $validated['schedule_id']
                    : null,
                'checklist' => $validated['checklist'] ?? null,
            ], $this->actor($request), 'admin');
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['checklist' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(422);
        }

        $message = "Unit {$unit->code} berhasil dicatat.";

        Inertia::flash('status', $message);

        return redirect()->route('units.show', $unit)->with('status', $message);
    }

    public function show(Unit $unit): Response
    {
        Gate::authorize('view', $unit);

        $unit->load(['client:id,name,address', 'schedule:id,code,starts_at']);
        $notes = $unit->notes()->orderBy('created_at')->orderBy('id')->get();
        $logs = $unit->statusLogs()->orderBy('id')->get();

        return Inertia::render('Units/Show', [
            'unit' => [
                'id' => (int) $unit->id,
                'code' => (string) $unit->code,
                'client' => $unit->client ? [
                    'id' => (int) $unit->client->id,
                    'name' => (string) $unit->client->name,
                    'address' => $unit->client->address,
                ] : null,
                'schedule' => $unit->schedule ? [
                    'id' => (int) $unit->schedule->id,
                    'code' => (string) $unit->schedule->code,
                    'starts_at' => $unit->schedule->starts_at?->toIso8601String(),
                ] : null,
                'checklist' => $unit->checklist,
                'status' => $unit->status->value,
                'status_label' => $unit->status->label(),
                'collected_at' => $unit->collected_at?->toIso8601String(),
                'version' => (int) $unit->version,
                'created_at' => $unit->created_at?->toIso8601String(),
                'updated_at' => $unit->updated_at?->toIso8601String(),
            ],
            'notes' => $notes->map(fn (UnitNote $note): array => [
                'id' => (int) $note->id,
                'body' => (string) $note->body,
                'client_visible' => (bool) $note->client_visible,
                'author' => (string) $note->author,
                'created_at' => $note->created_at?->toIso8601String(),
            ])->all(),
            'statusLogs' => $logs->map(fn (UnitStatusLog $log): array => [
                'id' => (int) $log->id,
                'status' => $log->status->value,
                'status_label' => $log->status->label(),
                'approved_amount' => $log->approved_amount,
                'channel' => $log->channel?->value,
                'actor' => (string) $log->actor,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->all(),
            'statuses' => $this->statusOptions(),
            'nextStatus' => $this->nextStatus($unit->status),
            'channels' => $this->channelOptions(),
            'statusLinkAvailable' => true,
            'portalTokens' => PortalTokenPresenter::activeFor($unit),
        ]);
    }

    public function storeNote(StoreUnitNoteRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('storeNote', $unit);

        $validated = $request->validated();
        $this->notes->addNote(
            $unit,
            (string) $validated['body'],
            (bool) ($validated['client_visible'] ?? false),
            $this->actor($request),
        );

        $message = 'Catatan kondisi ditambahkan.';

        Inertia::flash('status', $message);

        return redirect()->route('units.show', $unit)->with('status', $message);
    }

    public function updateChecklist(Request $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('update', $unit);

        $validated = $request->validate([
            'checklist' => ['required', 'array'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $updated = $this->units->updateChecklist(
                $unit,
                $validated['checklist'],
                (int) $validated['version'],
                $this->actor($request),
                'admin',
            );
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data unit sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->withInput()
                ->setStatusCode(409);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['checklist' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(422);
        }

        $message = "Checklist unit {$updated->code} diperbarui.";

        Inertia::flash('status', $message);

        return redirect()->route('units.show', $unit)->with('status', $message);
    }

    public function transition(TransitionUnitRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('transition', $unit);

        $validated = $request->validated();
        $amount = $validated['approved_amount'] ?? null;
        $channel = $validated['channel'] ?? null;

        try {
            $updated = $this->units->transition(
                $unit,
                UnitStatus::from((string) $validated['status']),
                (int) $validated['version'],
                $this->actor($request),
                'admin',
                $amount !== null && $amount !== '' ? (int) $amount : null,
                $channel !== null && $channel !== '' ? UnitNoteChannel::from((string) $channel) : null,
                $validated['evidence'] ?? null,
            );
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data unit sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->withInput()
                ->setStatusCode(409);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['status' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(422);
        }

        $message = "Status unit {$updated->code} menjadi {$updated->status->label()}.";

        Inertia::flash('status', $message);

        return redirect()->route('units.show', $unit)->with('status', $message);
    }

    public function approve(ApproveUnitRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('approve', $unit);

        $validated = $request->validated();

        try {
            $this->units->recordApproval(
                $unit,
                (int) $validated['approved_amount'],
                UnitNoteChannel::from((string) $validated['channel']),
                $this->actor($request),
                $validated['evidence'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['approved_amount' => $exception->getMessage()])
                ->withInput()
                ->setStatusCode(422);
        }

        $message = "Persetujuan biaya unit {$unit->code} dicatat.";

        Inertia::flash('status', $message);

        return redirect()->route('units.show', $unit)->with('status', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Unit $unit): array
    {
        $checklist = is_array($unit->checklist) ? $unit->checklist : [];

        return [
            'id' => (int) $unit->id,
            'code' => (string) $unit->code,
            'client_id' => (int) $unit->client_id,
            'client_name' => (string) ($unit->client?->name ?? 'Klien'),
            'schedule_id' => $unit->schedule_id !== null ? (int) $unit->schedule_id : null,
            'schedule_code' => $unit->schedule?->code,
            'status' => $unit->status->value,
            'status_label' => $unit->status->label(),
            'kurang_count' => is_array($checklist['kurang'] ?? null) ? count($checklist['kurang']) : 0,
            'lebih_count' => is_array($checklist['lebih'] ?? null) ? count($checklist['lebih']) : 0,
            'collected_at' => $unit->collected_at?->toIso8601String(),
            'version' => (int) $unit->version,
            'updated_at' => $unit->updated_at?->toIso8601String(),
            'created_at' => $unit->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_map(static fn (UnitStatus $status): array => [
            'value' => $status->value,
            'label' => $status->label(),
        ], UnitStatus::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function channelOptions(): array
    {
        $labels = [
            'telegram' => 'Telegram',
            'whatsapp' => 'WhatsApp',
            'tatap_muka' => 'Tatap muka',
            'telepon' => 'Telepon',
            'lainnya' => 'Lainnya',
        ];

        return array_map(static fn (UnitNoteChannel $channel): array => [
            'value' => $channel->value,
            'label' => $labels[$channel->value] ?? $channel->value,
        ], UnitNoteChannel::cases());
    }

    /**
     * @return array{value: string, label: string}|null
     */
    private function nextStatus(UnitStatus $status): ?array
    {
        $next = match ($status) {
            UnitStatus::Diterima => UnitStatus::Diagnosa,
            UnitStatus::Diagnosa => UnitStatus::MenungguPersetujuan,
            UnitStatus::MenungguPersetujuan => UnitStatus::Dikerjakan,
            UnitStatus::Dikerjakan => UnitStatus::Selesai,
            UnitStatus::Selesai => UnitStatus::Diambil,
            UnitStatus::Diambil => null,
        };

        return $next !== null ? ['value' => $next->value, 'label' => $next->label()] : null;
    }

    private function actor(Request $request): string
    {
        return (string) ($request->user()?->email ?? 'admin');
    }
}

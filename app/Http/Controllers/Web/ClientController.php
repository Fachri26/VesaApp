<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Schedule;
use App\Services\Clients\ClientMergeService;
use App\Services\Clients\ClientService;
use App\Services\Documents\PaymentLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ClientController extends Controller
{
    public function __construct(
        private readonly ClientService $clients,
        private readonly ClientMergeService $merges,
        private readonly PaymentLedger $ledger,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Client::class);

        $filters = [
            'search' => (string) $request->query('search', ''),
            'type' => (string) $request->query('type', 'semua'),
            'status' => (string) $request->query('status', 'aktif'),
        ];

        if (! in_array($filters['type'], ['semua', 'perorangan', 'instansi'], true)) {
            $filters['type'] = 'semua';
        }

        if (! in_array($filters['status'], ['aktif', 'arsip', 'semua'], true)) {
            $filters['status'] = 'aktif';
        }

        $paginator = $this->clients->searchClients($filters);

        return Inertia::render('Clients/Index', [
            'filters' => $filters,
            'clients' => [
                'data' => collect($paginator->items())->map(fn (Client $client): array => $this->summary($client))->all(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Client::class);

        return Inertia::render('Clients/Form', [
            'client' => null,
        ]);
    }

    public function store(StoreClientRequest $request): RedirectResponse
    {
        $client = $this->clients->createClient($request->validated(), $request->user());

        return redirect()->route('clients.show', $client)->with('status', 'Klien berhasil ditambahkan.');
    }

    public function show(Client $client): Response
    {
        Gate::authorize('view', $client);

        $client->load([
            'contacts.aliases',
            'contacts.clients:id,name',
            'mergedInto:id,name',
        ]);

        $historyIds = $this->merges->historyClientIds($client);

        $schedules = Schedule::query()
            ->withTrashed()
            ->whereIn('client_id', $historyIds)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();

        $attachedIds = $client->contacts->pluck('id')->all();
        $availableContacts = Contact::query()
            ->with('aliases:id,contact_id,alias')
            ->whereNotIn('id', $attachedIds)
            ->orderBy('name')
            ->get();

        $historyDocuments = Document::query()
            ->with('client:id,name')
            ->whereIn('client_id', $historyIds)
            ->orderByDesc('issued_on')
            ->orderByDesc('id')
            ->get();

        $documents = $historyDocuments
            ->map(fn (Document $document): array => $this->documentSummary($document))
            ->all();

        $receivables = $historyDocuments
            ->filter(static function (Document $document): bool {
                $status = $document->status?->value ?? (string) $document->status;

                return $document->type?->value === 'invoice'
                    && ! in_array($status, ['Draft', 'Lunas', 'Dibatalkan'], true);
            })
            ->map(fn (Document $document): array => $this->receivableSummary($document))
            ->values()
            ->all();

        return Inertia::render('Clients/Show', [
            'client' => $this->detail($client),
            'contacts' => $client->contacts->map(fn (Contact $contact): array => $this->contact($contact, true))->all(),
            'availableContacts' => $availableContacts->map(fn (Contact $contact): array => $this->contact($contact, false))->all(),
            'schedules' => $schedules->map(fn (Schedule $schedule): array => $this->schedule($schedule))->all(),
            'documents' => $documents,
            'receivables' => $receivables,
            'canDelete' => ! $this->clients->clientHasHistory($client),
        ]);
    }

    public function edit(Client $client): Response
    {
        Gate::authorize('update', $client);

        return Inertia::render('Clients/Form', [
            'client' => $this->formClient($client),
        ]);
    }

    public function update(UpdateClientRequest $request, Client $client): RedirectResponse
    {
        $this->clients->updateClient($client, $request->validated(), $request->user());

        return redirect()->route('clients.show', $client)->with('status', 'Klien berhasil diperbarui.');
    }

    public function archive(Client $client): RedirectResponse
    {
        Gate::authorize('archive', $client);

        $this->clients->archiveClient($client, request()->user());

        return redirect()->route('clients.show', $client)->with('status', 'Klien diarsipkan.');
    }

    public function destroy(Client $client): RedirectResponse
    {
        Gate::authorize('delete', $client);

        $result = $this->clients->deleteOrArchiveClient($client, request()->user());

        if ($result === 'archived') {
            return redirect()
                ->route('clients.show', $client)
                ->with('status', 'Klien memiliki riwayat sehingga hanya diarsipkan.');
        }

        return redirect()->route('clients.index')->with('status', 'Klien dihapus permanen.');
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Client $client): array
    {
        $firstContact = $client->contacts->first();

        return [
            'id' => $client->id,
            'type' => $client->type?->value,
            'name' => $client->name,
            'address' => $client->address,
            'default_due_days' => $client->default_due_days,
            'archived_at' => $client->archived_at?->toIso8601String(),
            'updated_at' => $client->updated_at?->toIso8601String(),
            'contact_summary' => $firstContact ? [
                'name' => $firstContact->name,
                'phone' => $firstContact->phone,
            ] : null,
            'contact_count' => $client->contacts->count(),
            'merged_into' => $client->mergedInto ? [
                'id' => $client->mergedInto->id,
                'name' => $client->mergedInto->name,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formClient(Client $client): array
    {
        return [
            'id' => $client->id,
            'type' => $client->type?->value,
            'name' => $client->name,
            'address' => $client->address,
            'notes' => $client->notes,
            'default_due_days' => $client->default_due_days,
            'archived_at' => $client->archived_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Client $client): array
    {
        return $this->formClient($client) + [
            'merged_into' => $client->mergedInto ? [
                'id' => $client->mergedInto->id,
                'name' => $client->mergedInto->name,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function documentSummary(Document $document): array
    {
        $status = $document->status?->value ?? (string) $document->status;

        return [
            'id' => (int) $document->id,
            'type' => $document->type?->value ?? (string) $document->type,
            'number' => $document->number,
            'display_number' => $document->number ?? 'Draft',
            'status' => $status,
            'client_id' => (int) $document->client_id,
            'client_name' => $document->client?->name,
            'subject' => $document->subject,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'total' => (int) $document->total,
            'locked' => $status !== 'Draft',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receivableSummary(Document $document): array
    {
        $total = (int) $document->total;
        $paid = $this->ledger->net((int) $document->id);

        return [
            'id' => (int) $document->id,
            'number' => $document->number,
            'display_number' => $document->number ?? 'Draft',
            'status' => $document->status?->value ?? (string) $document->status,
            'client_id' => (int) $document->client_id,
            'client_name' => $document->client?->name,
            'subject' => $document->subject,
            'due_on' => $document->due_on?->toDateString(),
            'total' => $total,
            'paid' => $paid,
            'remaining' => max(0, $total - $paid),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contact(Contact $contact, bool $withClients): array
    {
        $data = [
            'id' => $contact->id,
            'name' => $contact->name,
            'phone' => $contact->phone,
            'notes' => $contact->notes,
            'aliases' => $contact->aliases
                ->map(fn ($alias): array => ['id' => $alias->id, 'alias' => $alias->alias])
                ->values()
                ->all(),
        ];

        if ($withClients) {
            $data['clients'] = $contact->clients
                ->map(fn (Client $linked): array => ['id' => $linked->id, 'name' => $linked->name])
                ->values()
                ->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function schedule(Schedule $schedule): array
    {
        $statusLabels = [
            'terjadwal' => 'Terjadwal',
            'tentatif' => 'Tentatif',
            'menunggu_konfirmasi' => 'Menunggu konfirmasi',
            'selesai' => 'Selesai',
            'dibatalkan' => 'Dibatalkan',
            'belum_sepakat' => 'Belum sepakat',
        ];

        $jobLabels = [
            'laptop_komputer' => 'Laptop dan komputer',
            'cctv' => 'CCTV',
            'listrik_jaringan' => 'Listrik dan jaringan',
            'lainnya' => 'Lainnya',
        ];

        $status = $schedule->status?->value ?? (string) $schedule->status;
        $jobType = $schedule->job_type?->value ?? (string) $schedule->job_type;

        return [
            'id' => $schedule->id,
            'code' => $schedule->code,
            'job_type' => $jobType,
            'job_type_label' => $jobLabels[$jobType] ?? $jobType,
            'status' => $status,
            'status_label' => $statusLabels[$status] ?? $status,
            'starts_at' => $schedule->starts_at?->toIso8601String(),
            'location' => $schedule->location,
            'problem' => $schedule->problem,
            'deleted_at' => $schedule->deleted_at?->toIso8601String(),
        ];
    }
}

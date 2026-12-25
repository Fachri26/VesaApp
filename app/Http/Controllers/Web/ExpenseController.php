<?php

namespace App\Http\Controllers\Web;

use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExpenseRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Services\Audit\VersionMismatchException;
use App\Services\Expenses\ExpenseService;
use App\Services\Expenses\UnbilledExpenseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly UnbilledExpenseService $unbilled,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Expense::class);

        $tab = (string) $request->query('tab', 'semua');

        if (! in_array($tab, ['semua', 'belum_ditagihkan', 'utang'], true)) {
            $tab = 'semua';
        }

        $status = (string) $request->query('status', 'semua');

        if (! in_array($status, ['semua', 'sudah_dibayar', 'belum_dibayar'], true)) {
            $status = 'semua';
        }

        $filters = [
            'tab' => $tab,
            'search' => trim((string) $request->query('search', '')),
            'from' => $this->dateFilter($request->query('from')),
            'to' => $this->dateFilter($request->query('to')),
            'category_id' => $this->idFilter($request->query('category_id')),
            'client_id' => $this->idFilter($request->query('client_id')),
            'status' => $status,
        ];

        $result = $this->expenses->searchExpenses($filters);
        /** @var LengthAwarePaginator $paginator */
        $paginator = $result['paginator'];
        $items = collect($paginator->items());
        $documentStatuses = $this->documentStatuses($items->pluck('document_item_id')->filter()->all());

        $selectedIds = $this->idList($request->query('selected', []));
        $selection = ['ids' => [], 'total' => '0', 'count' => 0];

        if ($tab === 'belum_ditagihkan' && $selectedIds !== []) {
            $selected = $this->unbilled->list(['ids' => $selectedIds]);
            $selection = [
                'ids' => array_map(static fn (array $row): int => (int) $row['id'], $selected['rows']),
                'total' => (string) $selected['total'],
                'count' => (int) $selected['count'],
            ];
        }

        return Inertia::render('Expenses/Index', [
            'filters' => $filters,
            'expenses' => [
                'data' => $items->map(function (Expense $expense) use ($documentStatuses): array {
                    $documentStatus = $expense->document_item_id !== null
                        ? ($documentStatuses[(int) $expense->document_item_id] ?? null)
                        : null;

                    return $this->summary($expense, $documentStatus);
                })->all(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'total' => (string) $result['total'],
            'selection' => $selection,
            'counts' => $result['counts'],
            'categories' => ExpenseCategory::query()
                ->orderBy('name')
                ->get()
                ->map(fn (ExpenseCategory $category): array => [
                    'id' => (int) $category->id,
                    'name' => $category->name,
                    'is_active' => (bool) $category->is_active,
                ])
                ->all(),
            'clients' => $this->activeClients(),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Expense::class);

        $today = now('Asia/Jakarta')->toDateString();

        return Inertia::render('Expenses/Form', [
            'expense' => null,
            'categories' => $this->activeCategories(),
            'clients' => $this->activeClients(),
            'schedules' => $this->scheduleOptions(),
            'defaults' => [
                'spent_on' => $today,
                'paid_on' => $today,
            ],
        ]);
    }

    public function store(StoreExpenseRequest $request): RedirectResponse
    {
        $expense = $this->expenses->createExpense($request->validated(), $request->user());

        return redirect()
            ->route('expenses.index')
            ->with('status', "Pengeluaran {$expense->code} berhasil dicatat.");
    }

    public function bill(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', Expense::class);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['invoice', 'quote'])],
            'expense_ids' => ['required', 'array', 'min:1', 'max:200'],
            'expense_ids.*' => ['integer', 'min:1'],
        ], [
            'type.required' => 'Pilih jenis dokumen yang akan dibuat.',
            'type.in' => 'Jenis dokumen tidak dikenal.',
            'expense_ids.required' => 'Pilih minimal satu pengeluaran yang belum ditagihkan.',
            'expense_ids.array' => 'Pilihan pengeluaran tidak valid.',
            'expense_ids.min' => 'Pilih minimal satu pengeluaran yang belum ditagihkan.',
            'expense_ids.*.integer' => 'Pengeluaran tidak valid.',
            'expense_ids.*.min' => 'Pengeluaran tidak valid.',
        ]);

        $expenseIds = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            $validated['expense_ids'],
        )));

        try {
            $this->unbilled->prefillItems($expenseIds);
        } catch (ValidationException $exception) {
            return redirect()
                ->route('expenses.index', ['tab' => 'belum_ditagihkan'])
                ->withErrors($exception->errors());
        }

        return redirect()->route('documents.create', [
            'type' => (string) $validated['type'],
            'from_expenses' => $expenseIds,
        ]);
    }

    public function edit(Expense $expense): Response
    {
        Gate::authorize('update', $expense);

        $expense->load(['category:id,name', 'client:id,name', 'schedule:id,code']);

        $categoryIds = ExpenseCategory::query()
            ->where('is_active', true)
            ->orWhere('id', $expense->category_id)
            ->orderBy('name')
            ->get();

        $clientIds = Client::query()
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->orWhere('id', $expense->client_id)
            ->orderBy('name')
            ->get();

        $documentStatus = $this->expenses->documentStatusFor($expense);
        $locked = $documentStatus !== null && $documentStatus !== 'Draft';

        return Inertia::render('Expenses/Form', [
            'expense' => [
                'id' => (int) $expense->id,
                'code' => $expense->code,
                'amount' => (int) $expense->amount,
                'category_id' => (int) $expense->category_id,
                'spent_on' => $expense->spent_on?->toDateString(),
                'item_name' => $expense->item_name,
                'supplier' => $expense->supplier,
                'notes' => $expense->notes,
                'status' => $expense->status?->value ?? (string) $expense->status,
                'paid_on' => $expense->paid_on?->toDateString(),
                'client_id' => $expense->client_id,
                'schedule_id' => $expense->schedule_id,
                'version' => (int) $expense->version,
                'document_item_id' => $expense->document_item_id,
                'locked' => $locked,
                'document_status' => $documentStatus,
            ],
            'categories' => $categoryIds->map(fn (ExpenseCategory $category): array => [
                'id' => (int) $category->id,
                'name' => $category->name,
                'is_active' => (bool) $category->is_active,
            ])->all(),
            'clients' => $clientIds->map(fn (Client $client): array => [
                'id' => (int) $client->id,
                'name' => $client->name,
            ])->all(),
            'schedules' => $this->scheduleOptions(),
            'defaults' => [
                'spent_on' => $expense->spent_on?->toDateString() ?? now('Asia/Jakarta')->toDateString(),
                'paid_on' => $expense->paid_on?->toDateString() ?? now('Asia/Jakarta')->toDateString(),
            ],
        ]);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): RedirectResponse
    {
        try {
            $updated = $this->expenses->updateExpense($expense, $request->validated(), $request->user());
        } catch (VersionMismatchException) {
            return back()
                ->withErrors(['version' => 'Data sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->setStatusCode(409);
        }

        return redirect()
            ->route('expenses.edit', $updated)
            ->with('status', 'Pengeluaran berhasil diperbarui.');
    }

    public function destroy(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('delete', $expense);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $locked = $this->expenses->isLockedByDocument($expense);

        $this->expenses->deleteExpense($expense, $request->user(), $validated['reason'] ?? null);

        return redirect()
            ->route('expenses.index')
            ->with('status', $locked ? 'Pengeluaran dibatalkan dan tautan dokumen dipertahankan.' : 'Pengeluaran dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Expense $expense, ?string $documentStatus): array
    {
        $status = $expense->status?->value ?? (string) $expense->status;
        $categoryName = $expense->category?->name ?? '-';
        $billable = strtolower($categoryName) === 'sparepart'
            && ($expense->client_id !== null || $expense->schedule_id !== null)
            && $expense->document_item_id === null;

        if ($status === ExpenseStatus::BelumDibayar->value) {
            $statusKey = 'utang';
            $statusLabel = 'Utang pemasok';
        } elseif ($billable) {
            $statusKey = 'belum_ditagihkan';
            $statusLabel = 'Belum ditagihkan';
        } else {
            $statusKey = 'lunas';
            $statusLabel = 'Lunas';
        }

        $resolvedClientId = $expense->client_id ?? $expense->schedule?->client_id;
        $resolvedClientName = $expense->client?->name ?? $expense->schedule?->client?->name;

        return [
            'id' => (int) $expense->id,
            'code' => $expense->code,
            'category_id' => (int) $expense->category_id,
            'category_name' => $categoryName,
            'client_id' => $resolvedClientId !== null ? (int) $resolvedClientId : null,
            'client_name' => $resolvedClientName,
            'schedule_id' => $expense->schedule_id,
            'schedule_code' => $expense->schedule?->code,
            'amount' => (int) $expense->amount,
            'spent_on' => $expense->spent_on?->toDateString(),
            'paid_on' => $expense->paid_on?->toDateString(),
            'item_name' => $expense->item_name,
            'supplier' => $expense->supplier,
            'notes' => $expense->notes,
            'status' => $status,
            'status_key' => $statusKey,
            'status_label' => $statusLabel,
            'version' => (int) $expense->version,
            'document_item_id' => $expense->document_item_id,
            'document_status' => $documentStatus,
            'locked' => $documentStatus !== null && $documentStatus !== 'Draft',
        ];
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, string>
     */
    private function documentStatuses(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return DB::table('document_items')
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->whereIn('document_items.id', $itemIds)
            ->pluck('documents.status', 'document_items.id')
            ->mapWithKeys(fn ($status, $id): array => [(int) $id => (string) $status])
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, is_active: bool}>
     */
    private function activeCategories(): array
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
     * @return list<array{id: int, name: string}>
     */
    private function activeClients(): array
    {
        return Client::query()
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->orderBy('name')
            ->get()
            ->map(fn (Client $client): array => [
                'id' => (int) $client->id,
                'name' => $client->name,
            ])
            ->all();
    }

    /**
     * @return list<array{id: int, client_id: int, code: string, starts_at: string|null, status: string}>
     */
    private function scheduleOptions(?int $onlyClientId = null): array
    {
        return Schedule::query()
            ->whereNull('deleted_at')
            ->when($onlyClientId !== null, fn ($query) => $query->where('client_id', $onlyClientId))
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

    private function dateFilter(mixed $value): string
    {
        $text = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? $text : '';
    }

    private function idFilter(mixed $value): string
    {
        $text = trim((string) $value);

        return ctype_digit($text) ? $text : '';
    }

    /**
     * @return list<int>
     */
    private function idList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit(trim($item)))) {
                $id = (int) $item;

                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}

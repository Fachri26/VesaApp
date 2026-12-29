<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDocumentRequest;
use App\Http\Requests\UpdateDocumentRequest;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\DocumentSnapshot;
use App\Models\Schedule;
use App\Services\Audit\VersionMismatchException;
use App\Services\Business\BusinessProfileService;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\DocumentDraftService;
use App\Services\Documents\DocumentStateMachine;
use App\Services\Documents\ItemSuggestionProvider;
use App\Services\Documents\SnapshotBuilder;
use App\Services\Expenses\PrefillResult;
use App\Services\Expenses\UnbilledExpenseService;
use App\Services\Payments\PaymentLedger;
use App\Services\Payments\ReceiptService;
use App\Services\Reports\MarginReportService;
use App\Services\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DocumentController extends Controller
{
    private const TAB_TYPES = [
        'penawaran' => DocumentType::Quote,
        'invoice' => DocumentType::Invoice,
        'kwitansi' => DocumentType::Receipt,
    ];

    private const TYPE_TABS = [
        'quote' => 'penawaran',
        'invoice' => 'invoice',
        'receipt' => 'kwitansi',
    ];

    private const UNIT_SUGGESTIONS = ['unit', 'titik', 'pasang', 'paket', 'pcs'];

    public function __construct(
        private readonly DocumentDraftService $drafts,
        private readonly ItemSuggestionProvider $suggestions,
        private readonly SettingsRepository $settings,
        private readonly BusinessProfileService $profiles,
        private readonly DocumentDates $dates,
        private readonly SnapshotBuilder $snapshots,
        private readonly PaymentLedger $ledger,
        private readonly DocumentStateMachine $state,
        private readonly ReceiptService $receipts,
        private readonly UnbilledExpenseService $unbilled,
        private readonly MarginReportService $margin,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Document::class);

        $tab = (string) $request->query('tab', 'invoice');

        if (! array_key_exists($tab, self::TAB_TYPES)) {
            $tab = 'invoice';
        }

        $type = self::TAB_TYPES[$tab];
        $statusOptions = DocumentStatus::forType($type);
        $status = (string) $request->query('status', 'semua');

        if ($status !== 'semua' && ! in_array($status, $statusOptions, true)) {
            $status = 'semua';
        }

        $filters = [
            'tab' => $tab,
            'search' => trim((string) $request->query('search', '')),
            'status' => $status,
            'from' => $this->dateFilter($request->query('from')),
            'to' => $this->dateFilter($request->query('to')),
        ];

        $query = Document::query()
            ->with(['client:id,name', 'receiptDetail'])
            ->where('type', $type->value)
            ->when($filters['status'] !== 'semua', fn ($builder) => $builder->where('status', $filters['status']))
            ->when($filters['from'] !== '', fn ($builder) => $builder->whereDate('issued_on', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn ($builder) => $builder->whereDate('issued_on', '<=', $filters['to']));

        if ($filters['search'] !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']).'%';

            $query->where(function ($inner) use ($like): void {
                $inner->whereRaw('number ILIKE ?', [$like])
                    ->orWhereRaw('subject ILIKE ?', [$like])
                    ->orWhereHas('client', fn ($client) => $client->whereRaw('name ILIKE ?', [$like]))
                    ->orWhereHas('receiptDetail', fn ($detail) => $detail->whereRaw('payer_name ILIKE ?', [$like]));
            });
        }

        $paginator = $query
            ->orderByDesc('issued_on')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Documents/Index', [
            'filters' => $filters,
            'documents' => [
                'data' => collect($paginator->items())
                    ->map(fn (Document $document): array => $this->summary($document))
                    ->all(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'counts' => $this->tabCounts(),
            'statusOptions' => $statusOptions,
            'canCreate' => true,
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        Gate::authorize('create', Document::class);

        $requested = (string) $request->query('type', 'invoice');

        if (in_array($requested, ['kwitansi', 'receipt'], true)) {
            return app(ReceiptController::class)->create();
        }

        $type = match ($requested) {
            'penawaran', 'quote' => DocumentType::Quote->value,
            default => DocumentType::Invoice->value,
        };

        $fromExpenses = $this->normalizeIdList($request->query('from_expenses', []));
        $prefill = null;

        if ($fromExpenses !== []) {
            try {
                $prefill = $this->unbilled->prefillItems($fromExpenses);
            } catch (ValidationException $exception) {
                return redirect()
                    ->route('expenses.index', ['tab' => 'belum_ditagihkan'])
                    ->withErrors($exception->errors());
            }
        }

        return Inertia::render('Documents/Form', $this->formProps(null, $type, $prefill));
    }

    public function store(StoreDocumentRequest $request): RedirectResponse
    {
        $document = $this->drafts->create($request->validated(), $request->user());
        $label = $document->type === DocumentType::Quote ? 'penawaran' : 'invoice';
        $tab = self::TYPE_TABS[$document->type?->value ?? (string) $document->type] ?? 'invoice';

        return redirect()
            ->route('documents.index', ['tab' => $tab])
            ->with('status', "Draft {$label} berhasil disimpan.");
    }

    public function show(Document $document): Response
    {
        Gate::authorize('view', $document);

        $document = $this->drafts->loadDocument((int) $document->id);

        return Inertia::render('Documents/Show', $this->showProps($document));
    }

    public function edit(Document $document): Response
    {
        Gate::authorize('update', $document);

        if ($document->type === DocumentType::Receipt) {
            return app(ReceiptController::class)->edit($document);
        }

        $document = $this->drafts->loadDocument((int) $document->id);
        $type = $document->type?->value ?? (string) $document->type;

        return Inertia::render('Documents/Form', $this->formProps($document, $type));
    }

    public function update(UpdateDocumentRequest $request, Document $document): RedirectResponse
    {
        try {
            $updated = $this->drafts->update($document, $request->validated(), $request->user());
        } catch (VersionMismatchException $exception) {
            return back()
                ->withErrors(['version' => 'Dokumen sudah berubah. Muat ulang halaman lalu coba lagi.'])
                ->with('latest', $exception->latestData())
                ->setStatusCode(409);
        } catch (DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $updatedStatus = $updated->status?->value ?? (string) $updated->status;
        $message = $updatedStatus === DocumentStatus::Draft->value
            ? 'Draft berhasil diperbarui.'
            : 'Perubahan dokumen tersimpan. Finalkan ulang untuk mengunci kembali.';

        if ($updatedStatus === DocumentStatus::Draft->value) {
            $tab = self::TYPE_TABS[$updated->type?->value ?? (string) $updated->type] ?? 'invoice';

            return redirect()
                ->route('documents.index', ['tab' => $tab])
                ->with('status', $message);
        }

        return redirect()
            ->route('documents.edit', $updated)
            ->with('status', $message);
    }

    public function destroy(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('delete', $document);

        $type = $document->type?->value ?? (string) $document->type;

        try {
            $this->drafts->deleteDraft($document, $request->user());
        } catch (DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        return redirect()
            ->route('documents.index', ['tab' => self::TYPE_TABS[$type] ?? 'invoice'])
            ->with('status', 'Draft dokumen dihapus.');
    }

    public function markWaiting(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('update', $document);

        try {
            $this->state->transition(
                (int) $document->id,
                DocumentStatus::MenungguCair->value,
                (string) $request->user()?->email,
                'Ditandai menunggu cair',
            );
        } catch (DocumentLockedException|InvalidTransitionException|\InvalidArgumentException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $message = 'Invoice ditandai menunggu cair.';
        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.show', $document)
            ->with('status', $message);
    }

    public function cancel(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('update', $document);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $reason = trim((string) $validated['reason']);

        if ($reason === '') {
            return back()->withErrors(['reason' => 'Alasan pembatalan wajib diisi.']);
        }

        try {
            $this->state->transition(
                (int) $document->id,
                DocumentStatus::Dibatalkan->value,
                (string) $request->user()?->email,
                $reason,
            );
        } catch (DocumentLockedException|InvalidTransitionException|\InvalidArgumentException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $type = $document->type?->value ?? (string) $document->type;
        $message = $type === DocumentType::Receipt->value ? 'Kwitansi dibatalkan.' : 'Invoice dibatalkan.';
        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.show', $document)
            ->with('status', $message);
    }

    public function convertQuote(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('convertQuote', $document);

        try {
            $invoice = $this->drafts->convertQuoteToInvoice($document, $request->user());
        } catch (DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        return redirect()
            ->route('documents.edit', $invoice)
            ->with('status', 'Penawaran berhasil dijadikan invoice draft.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formProps(?Document $document, string $type, ?PrefillResult $prefill = null): array
    {
        $includeClientId = $document !== null && $document->client_id !== null
            ? (int) $document->client_id
            : $prefill?->clientId;
        $clients = $this->clientOptions($includeClientId);
        $clientIds = array_map(static fn (array $client): int => $client['id'], $clients);

        return [
            'document' => $document !== null ? $this->documentProps($document) : null,
            'type' => $type,
            'clients' => $clients,
            'schedules' => $this->scheduleOptions($clientIds),
            'defaults' => $this->formDefaults(),
            'itemTypes' => $this->itemTypeOptions(),
            'unitSuggestions' => self::UNIT_SUGGESTIONS,
            'itemSuggestions' => $this->suggestions->descriptions(),
            'prefill' => $prefill?->toFormProps(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function showProps(Document $document): array
    {
        $status = $document->status?->value ?? (string) $document->status;
        $type = $document->type?->value ?? (string) $document->type;
        $isDraft = $status === DocumentStatus::Draft->value;
        $unlocked = $document->unlocked_at !== null;
        $locked = ! $isDraft && ! $unlocked;
        $isReceipt = $type === DocumentType::Receipt->value;

        $summary = $this->drafts->summaryFor($document);
        $rawItems = $this->snapshots->rawItems((int) $document->id);
        $items = [];

        foreach ($rawItems as $index => $item) {
            $items[] = [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'amount' => $summary['lines'][$index]['amount'] ?? 0,
                'position' => $item['position'],
            ];
        }

        $receiptData = $isReceipt
            ? $this->receiptPaymentRows($document)
            : ['rows' => [], 'has_reversed' => false];
        $receiptPayments = $receiptData['rows'];
        $hasLinked = $receiptPayments !== [];
        $detail = $isReceipt ? $document->receiptDetail : null;

        $payments = $type === DocumentType::Invoice->value
            ? $this->paymentRows((int) $document->id, $type, (int) $document->total)
            : [];
        $net = match ($type) {
            DocumentType::Invoice->value => $this->ledger->net((int) $document->id),
            DocumentType::Receipt->value => (int) $document->total,
            default => 0,
        };
        $remaining = $isReceipt ? 0 : max(0, (int) $document->total - $net);
        $overpaid = $type === DocumentType::Invoice->value ? max(0, $net - (int) $document->total) : 0;
        $history = $this->versionHistory((int) $document->id);
        $client = $document->client;
        $contact = $document->contact;
        $schedule = $document->schedule;

        $canReplace = false;
        $canRecordPayment = $type === DocumentType::Invoice->value
            && in_array($status, [
                DocumentStatus::Draft->value,
                DocumentStatus::Terkirim->value,
                DocumentStatus::MenungguCair->value,
                DocumentStatus::DibayarSebagian->value,
            ], true);
        $canMarkWaiting = $type === DocumentType::Invoice->value
            && $status === DocumentStatus::Terkirim->value
            && ! $unlocked;
        $canCancel = ! $isDraft && ! $unlocked && (
            ($type === DocumentType::Invoice->value
                && in_array($status, [DocumentStatus::Terkirim->value, DocumentStatus::MenungguCair->value], true)
                && $net === 0)
            || ($isReceipt && $status === DocumentStatus::Terbit->value)
        );

        if (! $isDraft && ! $unlocked) {
            $canReplace = match ($type) {
                DocumentType::Invoice->value => $net === 0
                    && in_array($status, [DocumentStatus::Terkirim->value, DocumentStatus::MenungguCair->value], true),
                DocumentType::Receipt->value => $status === DocumentStatus::Terbit->value && ! $hasLinked,
                DocumentType::Quote->value => $status === DocumentStatus::Terkirim->value,
                default => false,
            };
        }

        $paymentWarning = $receiptData['has_reversed']
            ? 'Pembayaran yang dirujuk kwitansi ini telah dibalik. Kwitansi tetap berlaku sebagai dokumen historis dan tidak berubah.'
            : null;

        $props = [
            'document' => [
                'id' => (int) $document->id,
                'type' => $type,
                'number' => $document->number,
                'display_number' => $document->number ?? 'Draft',
                'status' => $status,
                'version' => (int) $document->version,
                'locked' => $locked,
                'is_draft' => $isDraft,
                'is_unlocked' => $unlocked,
                'can_finalize' => $isDraft || $unlocked,
                'can_edit' => $isDraft || $unlocked,
                'can_unlock' => ! $isDraft && ! $unlocked,
                'can_replace' => $canReplace,
                'can_record_payment' => $canRecordPayment,
                'can_mark_waiting' => $canMarkWaiting,
                'can_cancel' => $canCancel,
                'can_delete' => $isDraft,
                'can_convert' => $type === DocumentType::Quote->value
                    && ! in_array($status, [DocumentStatus::Ditolak->value, DocumentStatus::Kedaluwarsa->value], true),
                'subject' => $document->subject,
                'job_location' => $document->job_location,
                'issued_on' => $document->issued_on?->toDateString(),
                'due_on' => $document->due_on?->toDateString(),
                'work_completed_on' => $document->work_completed_on?->toDateString(),
                'valid_until' => $document->valid_until?->toDateString(),
                'estimated_days' => $document->estimated_days,
                'payment_terms' => $document->payment_terms,
                'warranty' => $document->warranty,
                'notes' => $document->notes,
                'discount' => (int) $document->discount,
                'total' => (int) $document->total,
                'finalized_at' => $history['finalized_at'],
                'finalized_by' => $history['finalized_by'],
                'unlocked_at' => $document->unlocked_at !== null
                    ? CarbonImmutable::instance($document->unlocked_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
                'unlocked_by' => $document->unlocked_by,
                'receipt_details' => $detail !== null ? [
                    'payer_name' => $detail->payer_name,
                    'category' => $detail->category,
                    'method' => $detail->method,
                ] : null,
                'has_linked_payments' => $hasLinked,
                'has_reversed_payment' => $receiptData['has_reversed'],
                'payment_warning' => $paymentWarning,
                'client' => $client !== null ? [
                    'id' => (int) $client->id,
                    'name' => $client->name,
                    'address' => $client->address,
                ] : null,
                'contact' => $contact !== null ? [
                    'id' => (int) $contact->id,
                    'name' => $contact->name,
                    'phone' => $contact->phone,
                ] : null,
                'schedule' => $schedule !== null ? [
                    'id' => (int) $schedule->id,
                    'code' => $schedule->code,
                    'status' => $schedule->status?->value ?? (string) $schedule->status,
                    'location' => $schedule->location,
                    'starts_at' => $schedule->starts_at?->toIso8601String(),
                    'completed_on' => $schedule->completed_on?->toDateString(),
                ] : null,
            ],
            'items' => $items,
            'totals' => [
                'subtotal' => $summary['subtotal'],
                'discount' => $summary['discount'],
                'tax' => $summary['tax'],
                'total' => $summary['total'],
            ],
            'payments' => $payments,
            'receipt_payments' => $receiptPayments,
            'receiptable_payments' => $type === DocumentType::Invoice->value
                ? $this->receipts->receiptablePayments((int) $document->id)
                : [],
            'payment_summary' => [
                'net' => $net,
                'remaining' => $remaining,
                'overpaid' => $overpaid,
                'sisa' => (string) $remaining,
                'kredit' => (string) $overpaid,
            ],
            'versions' => $history['versions'],
            'next_number' => $isDraft ? $this->nextNumberPreview($document) : null,
            'download_url' => '/dokumen/'.$document->id.'/pdf',
            'today' => CarbonImmutable::now(DocumentDates::TIMEZONE)->toDateString(),
        ];

        $user = auth()->user();

        if ($user !== null && $user->role === 'admin') {
            $props['margin'] = $this->margin->forDocument((int) $document->id)->toArray();
        }

        return $props;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_reversed: bool}
     */
    private function receiptPaymentRows(Document $document): array
    {
        $linked = DB::table('receipt_payments')
            ->join('payments', 'payments.id', '=', 'receipt_payments.payment_id')
            ->leftJoin('documents as invoice', 'invoice.id', '=', 'payments.invoice_id')
            ->where('receipt_payments.receipt_id', $document->id)
            ->orderBy('payments.paid_on')
            ->orderBy('payments.id')
            ->get([
                'payments.id',
                'payments.invoice_id',
                'payments.paid_on',
                'payments.amount',
                'payments.method',
                'payments.category',
                'payments.notes',
                'payments.is_overpayment',
                'payments.reversal_of_id',
                'payments.created_at',
                'invoice.number as invoice_number',
                'invoice.total as invoice_total',
            ]);

        if ($linked->isEmpty()) {
            return ['rows' => [], 'has_reversed' => false];
        }

        $invoiceId = null;
        $invoiceTotal = 0;

        foreach ($linked as $row) {
            if ($row->invoice_id !== null) {
                $invoiceId = (int) $row->invoice_id;
                $invoiceTotal = (int) $row->invoice_total;
                break;
            }
        }

        $labels = [];

        if ($invoiceId !== null) {
            $all = DB::table('payments as p')
                ->where('p.invoice_id', $invoiceId)
                ->whereNull('p.reversal_of_id')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw('1'))
                        ->from('payments as rev')
                        ->whereColumn('rev.reversal_of_id', 'p.id');
                })
                ->orderBy('p.paid_on')
                ->orderBy('p.id')
                ->get(['p.id', 'p.amount', 'p.is_overpayment']);

            $cumulative = 0;

            foreach ($all as $payment) {
                $amount = (int) $payment->amount;

                if ((bool) $payment->is_overpayment) {
                    $label = 'Kelebihan bayar';
                } elseif ($cumulative === 0 && $amount < $invoiceTotal) {
                    $label = 'DP';
                    $cumulative += $amount;
                } else {
                    $label = 'Pelunasan';
                    $cumulative += $amount;
                }

                $labels[(int) $payment->id] = $label;
            }
        }

        $ids = $linked->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $reversals = DB::table('payments')
            ->whereIn('reversal_of_id', $ids)
            ->get(['id', 'reversal_of_id', 'paid_on', 'notes', 'created_at'])
            ->keyBy('reversal_of_id');

        $rows = [];
        $hasReversed = false;

        foreach ($linked as $row) {
            $id = (int) $row->id;
            $reversal = $reversals->get($id);
            $isReversal = $row->reversal_of_id !== null;
            $reversed = ! $isReversal && $reversal !== null;

            if ($reversed) {
                $hasReversed = true;
            }

            if ($isReversal) {
                $label = 'Pembalik';
            } elseif ($reversed) {
                $label = 'Dibatalkan';
            } elseif (isset($labels[$id])) {
                $label = $labels[$id];
            } elseif ((bool) $row->is_overpayment) {
                $label = 'Kelebihan bayar';
            } else {
                $label = match ((string) $row->category) {
                    'servis_langsung' => 'Servis langsung',
                    'penjualan_langsung' => 'Penjualan langsung',
                    default => 'Pembayaran',
                };
            }

            $rows[] = [
                'id' => $id,
                'paid_on' => (string) $row->paid_on,
                'amount' => (int) $row->amount,
                'method' => (string) $row->method,
                'category' => $row->category !== null ? (string) $row->category : null,
                'notes' => $row->notes !== null ? (string) $row->notes : null,
                'is_overpayment' => (bool) $row->is_overpayment,
                'is_reversal' => $isReversal,
                'reversed' => $reversed,
                'label' => $label,
                'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                'invoice_number' => $row->invoice_number !== null ? (string) $row->invoice_number : null,
                'created_at' => $row->created_at !== null
                    ? CarbonImmutable::parse((string) $row->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
                'reversal' => $reversal !== null ? [
                    'id' => (int) $reversal->id,
                    'paid_on' => (string) $reversal->paid_on,
                    'notes' => $reversal->notes !== null ? (string) $reversal->notes : null,
                    'created_at' => $reversal->created_at !== null
                        ? CarbonImmutable::parse((string) $reversal->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                        : null,
                ] : null,
            ];
        }

        return ['rows' => $rows, 'has_reversed' => $hasReversed];
    }

    private function nextNumberPreview(Document $document): ?string
    {
        if ($document->issued_on === null) {
            return null;
        }

        $type = $document->type?->value ?? (string) $document->type;
        $year = (int) $document->issued_on->format('Y');
        $month = (int) $document->issued_on->format('n');
        $romans = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
        $last = DB::table('document_counters')
            ->where('type', $type)
            ->where('year', $year)
            ->value('last_number');
        $next = ((int) ($last ?? 0)) + 1;
        $prefix = match ($type) {
            DocumentType::Quote->value => 'SP-',
            DocumentType::Receipt->value => 'KW-',
            default => '',
        };

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT).'/VC/'.$romans[$month - 1].'/'.$year;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paymentRows(int $documentId, string $type, int $total): array
    {
        if ($type !== DocumentType::Invoice->value) {
            return [];
        }

        $rows = DB::table('payments')
            ->where('invoice_id', $documentId)
            ->orderBy('paid_on')
            ->orderBy('id')
            ->get();

        $reversals = [];

        foreach ($rows as $row) {
            if ($row->reversal_of_id !== null) {
                $reversals[(int) $row->reversal_of_id] = $row;
            }
        }

        $result = [];
        $cumulative = 0;

        foreach ($rows as $row) {
            $isReversal = $row->reversal_of_id !== null;
            $reversed = ! $isReversal && isset($reversals[(int) $row->id]);
            $amount = (int) $row->amount;

            if ($isReversal) {
                $label = 'Pembalik';
            } elseif ($reversed) {
                $label = 'Dibatalkan';
            } elseif ($row->is_overpayment) {
                $label = 'Kelebihan bayar';
            } else {
                $label = $cumulative === 0 && $amount < $total ? 'DP' : 'Pelunasan';
                $cumulative += $amount;
            }

            $reversalRow = $reversed ? $reversals[(int) $row->id] : null;

            $result[] = [
                'id' => (int) $row->id,
                'paid_on' => (string) $row->paid_on,
                'amount' => $amount,
                'method' => (string) $row->method,
                'notes' => $row->notes !== null ? (string) $row->notes : null,
                'is_overpayment' => (bool) $row->is_overpayment,
                'is_reversal' => $isReversal,
                'reversed' => $reversed,
                'reversal_of_id' => $row->reversal_of_id !== null ? (int) $row->reversal_of_id : null,
                'label' => $label,
                'created_at' => $row->created_at !== null
                    ? CarbonImmutable::parse((string) $row->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
                'reversal' => $reversalRow !== null ? [
                    'id' => (int) $reversalRow->id,
                    'paid_on' => (string) $reversalRow->paid_on,
                    'notes' => $reversalRow->notes !== null ? (string) $reversalRow->notes : null,
                    'created_at' => $reversalRow->created_at !== null
                        ? CarbonImmutable::parse((string) $reversalRow->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                        : null,
                ] : null,
            ];
        }

        return $result;
    }

    /**
     * @return array{versions: list<array{version: int, label: string, actor: string|null, created_at: string|null, download_url: string|null}>, finalized_at: string|null, finalized_by: string|null}
     */
    private function versionHistory(int $documentId): array
    {
        $snapshots = DocumentSnapshot::query()
            ->where('document_id', $documentId)
            ->orderByDesc('version')
            ->get(['id', 'version', 'created_at']);

        $entryVersions = DB::table('entry_versions')
            ->where('entry_type', 'document')
            ->where('entry_id', $documentId)
            ->orderByDesc('version')
            ->get(['version', 'source', 'created_at']);

        $auditRows = DB::table('audit_logs')
            ->where('entry_type', 'document')
            ->where('entry_id', $documentId)
            ->whereIn('action', ['finalized', 'refinalized', 'unlocked'])
            ->orderBy('id')
            ->get(['action', 'actor', 'changes']);

        $finalAudits = [];
        $unlockVersions = [];

        foreach ($auditRows as $row) {
            $changes = is_string($row->changes)
                ? json_decode($row->changes, true)
                : (array) $row->changes;

            if (! is_array($changes) || ! isset($changes['version'])) {
                continue;
            }

            $version = (int) $changes['version'];

            if ((string) $row->action === 'unlocked') {
                $unlockVersions[$version] = true;

                continue;
            }

            $finalAudits[$version] = [
                'action' => (string) $row->action,
                'actor' => $row->actor !== null ? (string) $row->actor : null,
            ];
        }

        $versions = [];
        $snapshotVersions = [];

        foreach ($snapshots as $snapshot) {
            $version = (int) $snapshot->version;
            $snapshotVersions[$version] = true;
            $audit = $finalAudits[$version] ?? null;

            $versions[] = [
                'version' => $version,
                'label' => ($audit['action'] ?? null) === 'refinalized' ? 'Difinalkan ulang' : 'Difinalkan',
                'actor' => $audit['actor'] ?? null,
                'created_at' => $snapshot->created_at !== null
                    ? CarbonImmutable::instance($snapshot->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
                'download_url' => '/dokumen/'.$documentId.'/versi/'.$version.'/pdf',
            ];
        }

        foreach ($entryVersions as $entryVersion) {
            $version = (int) $entryVersion->version;

            if (isset($snapshotVersions[$version])) {
                continue;
            }

            $label = $version === 1
                ? 'Draft dibuat'
                : (isset($unlockVersions[$version]) ? 'Kunci dibuka' : 'Draft diperbarui');

            $versions[] = [
                'version' => $version,
                'label' => $label,
                'actor' => null,
                'created_at' => $entryVersion->created_at !== null
                    ? CarbonImmutable::parse((string) $entryVersion->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
                'download_url' => null,
            ];
        }

        usort($versions, static fn (array $a, array $b): int => $b['version'] <=> $a['version']);

        $latestSnapshot = $snapshots->first();
        $latestVersion = $latestSnapshot !== null ? (int) $latestSnapshot->version : null;

        return [
            'versions' => $versions,
            'finalized_at' => $latestSnapshot?->created_at !== null
                ? CarbonImmutable::instance($latestSnapshot->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                : null,
            'finalized_by' => $latestVersion !== null ? ($finalAudits[$latestVersion]['actor'] ?? null) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Document $document): array
    {
        $status = $document->status?->value ?? (string) $document->status;
        $type = $document->type?->value ?? (string) $document->type;

        return [
            'id' => (int) $document->id,
            'type' => $type,
            'number' => $document->number,
            'display_number' => $document->number ?? 'Draft',
            'status' => $status,
            'client_id' => $document->client_id !== null ? (int) $document->client_id : null,
            'client_name' => $document->client?->name ?? $document->receiptDetail?->payer_name,
            'subject' => $document->subject,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'total' => (int) $document->total,
            'version' => (int) $document->version,
            'locked' => $status !== DocumentStatus::Draft->value,
            'can_convert' => $type === DocumentType::Quote->value
                && ! in_array($status, [DocumentStatus::Ditolak->value, DocumentStatus::Kedaluwarsa->value], true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function documentProps(Document $document): array
    {
        $status = $document->status?->value ?? (string) $document->status;
        $type = $document->type?->value ?? (string) $document->type;

        $itemIds = $document->items->map(static fn (DocumentItem $item): int => (int) $item->id)->all();
        $expenseIdsByItem = [];

        if ($itemIds !== []) {
            $linked = DB::table('expenses')
                ->whereIn('document_item_id', $itemIds)
                ->orderBy('id')
                ->get(['id', 'document_item_id']);

            foreach ($linked as $row) {
                $itemId = (int) $row->document_item_id;
                $expenseIdsByItem[$itemId][] = (int) $row->id;
            }
        }

        $items = $document->items
            ->map(fn (DocumentItem $item): array => [
                'id' => (int) $item->id,
                'type' => $item->type?->value ?? (string) $item->type,
                'description' => $item->description,
                'qty' => $this->qtyString($item),
                'unit' => $item->unit,
                'unit_price' => (int) $item->unit_price,
                'position' => (int) $item->position,
                'expense_ids' => $expenseIdsByItem[(int) $item->id] ?? [],
            ])
            ->values()
            ->all();

        return [
            'id' => (int) $document->id,
            'type' => $type,
            'number' => $document->number,
            'display_number' => $document->number ?? 'Draft',
            'status' => $status,
            'client_id' => $document->client_id !== null ? (int) $document->client_id : null,
            'contact_id' => $document->contact_id !== null ? (int) $document->contact_id : null,
            'schedule_id' => $document->schedule_id !== null ? (int) $document->schedule_id : null,
            'source_quote_id' => $document->source_quote_id !== null ? (int) $document->source_quote_id : null,
            'subject' => $document->subject,
            'job_location' => $document->job_location,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'work_completed_on' => $document->work_completed_on?->toDateString(),
            'valid_until' => $document->valid_until?->toDateString(),
            'estimated_days' => $document->estimated_days,
            'payment_terms' => $document->payment_terms,
            'warranty' => $document->warranty,
            'notes' => $document->notes,
            'discount' => (int) $document->discount,
            'total' => (int) $document->total,
            'version' => (int) $document->version,
            'locked' => $status !== DocumentStatus::Draft->value && $document->unlocked_at === null,
            'can_convert' => $type === DocumentType::Quote->value
                && ! in_array($status, [DocumentStatus::Ditolak->value, DocumentStatus::Kedaluwarsa->value], true),
            'items' => $items,
            'totals' => $this->drafts->summaryFor($document),
        ];
    }

    /**
     * @return list<array{id: int, name: string, address: string|null, default_due_days: int|null, is_active: bool, contacts: list<array{id: int, name: string}>}>
     */
    private function clientOptions(?int $includeClientId = null): array
    {
        $clients = Client::query()
            ->with('contacts')
            ->where(function ($query) use ($includeClientId): void {
                $query->where(function ($active): void {
                    $active->whereNull('archived_at')->whereNull('merged_into_id');
                });

                if ($includeClientId !== null) {
                    $query->orWhere('id', $includeClientId);
                }
            })
            ->orderBy('name')
            ->get();

        return $clients->map(fn (Client $client): array => [
            'id' => (int) $client->id,
            'name' => $client->name,
            'address' => $client->address,
            'default_due_days' => $client->default_due_days,
            'is_active' => $client->archived_at === null && $client->merged_into_id === null,
            'contacts' => $client->contacts
                ->map(fn (Contact $contact): array => [
                    'id' => (int) $contact->id,
                    'name' => $contact->name,
                ])
                ->values()
                ->all(),
        ])->all();
    }

    /**
     * @param  list<int>  $clientIds
     * @return list<array{id: int, client_id: int, code: string, starts_at: string|null, status: string, location: string|null, completed_on: string|null}>
     */
    private function scheduleOptions(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        return Schedule::query()
            ->whereNull('deleted_at')
            ->whereIn('client_id', $clientIds)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Schedule $schedule): array => [
                'id' => (int) $schedule->id,
                'client_id' => (int) $schedule->client_id,
                'code' => $schedule->code,
                'starts_at' => $schedule->starts_at?->toIso8601String(),
                'status' => $schedule->status?->value ?? (string) $schedule->status,
                'location' => $schedule->location,
                'completed_on' => $schedule->completed_on?->toDateString(),
            ])
            ->all();
    }

    /**
     * @return array{issued_on: string, due_days: int, valid_days: int, notes: string|null, payment_terms: string|null, warranty: string|null}
     */
    private function formDefaults(): array
    {
        $profile = $this->profiles->profile();

        return [
            'issued_on' => $this->dates->issuedOn()->toDateString(),
            'due_days' => (int) $this->settings->get('invoice.due_days'),
            'valid_days' => 14,
            'notes' => $profile->default_payment_terms,
            'payment_terms' => $profile->default_payment_terms,
            'warranty' => $profile->default_warranty,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function itemTypeOptions(): array
    {
        $labels = [
            ItemType::Jasa->value => 'Jasa',
            ItemType::Sparepart->value => 'Sparepart',
            ItemType::Paket->value => 'Paket',
            ItemType::Material->value => 'Material',
        ];

        return array_map(
            static fn (string $value): array => ['value' => $value, 'label' => $labels[$value]],
            ItemType::values(),
        );
    }

    /**
     * @return array{penawaran: int, invoice: int, kwitansi: int}
     */
    private function tabCounts(): array
    {
        $counts = Document::query()
            ->selectRaw('type, COUNT(*) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'penawaran' => (int) ($counts['quote'] ?? 0),
            'invoice' => (int) ($counts['invoice'] ?? 0),
            'kwitansi' => (int) ($counts['receipt'] ?? 0),
        ];
    }

    private function qtyString(DocumentItem $item): string
    {
        $raw = $item->getRawOriginal('qty');
        $text = is_string($raw) ? trim($raw) : (string) $raw;

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '0' : $text;
    }

    private function dateFilter(mixed $value): string
    {
        $text = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? $text : '';
    }

    /**
     * @return list<int>
     */
    private function normalizeIdList(mixed $value): array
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

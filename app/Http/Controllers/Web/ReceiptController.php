<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\PaymentRejectedException;
use App\Exceptions\Payments\SimilarPaymentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReceiptRequest;
use App\Http\Requests\UpdateReceiptRequest;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Services\Audit\VersionMismatchException;
use App\Services\Business\BusinessProfileService;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\DocumentDraftService;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\ItemSuggestionProvider;
use App\Services\Payments\ReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptController extends Controller
{
    private const UNIT_SUGGESTIONS = ['unit', 'titik', 'pasang', 'paket', 'pcs'];

    public function __construct(
        private readonly DocumentDraftService $drafts,
        private readonly ReceiptService $receipts,
        private readonly DocumentFinalizer $finalizer,
        private readonly ItemSuggestionProvider $suggestions,
        private readonly BusinessProfileService $profiles,
        private readonly DocumentDates $dates,
    ) {}

    public function create(): Response
    {
        Gate::authorize('create', 'receipt');

        return Inertia::render('Documents/ReceiptForm', $this->formProps(null));
    }

    public function store(StoreReceiptRequest $request): RedirectResponse
    {
        Gate::authorize('create', 'receipt');

        $payload = $this->receipts->prepareDirect($request->validated());
        $receipt = $this->receipts->saveDraft($payload, $request->user());
        $message = 'Draft kwitansi berhasil disimpan.';

        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.index', ['tab' => 'kwitansi'])
            ->with('status', $message);
    }

    public function fromPayments(StoreReceiptRequest $request, Document $document): RedirectResponse
    {
        Gate::authorize('create', 'receipt');

        $data = $request->validated();
        $payload = $this->receipts->prepareFromPayments(
            (int) $document->id,
            $data['payment_ids'] ?? [],
            $data,
        );
        $receipt = $this->receipts->saveDraft($payload, $request->user());
        $message = 'Draft kwitansi berhasil dibuat dari pembayaran.';

        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.index', ['tab' => 'kwitansi'])
            ->with('status', $message);
    }

    public function edit(Document $document): Response
    {
        Gate::authorize('update', $document);

        $receipt = $this->ensureReceipt($document);
        $receipt = $this->drafts->loadDocument((int) $receipt->id);

        return Inertia::render('Documents/ReceiptForm', $this->formProps($receipt));
    }

    public function update(UpdateReceiptRequest $request, Document $document): RedirectResponse
    {
        Gate::authorize('update', $document);

        $receipt = $this->ensureReceipt($document);

        try {
            $updated = $this->drafts->update($receipt, $request->validated(), $request->user());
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
            ? 'Draft kwitansi berhasil diperbarui.'
            : 'Perubahan kwitansi tersimpan. Finalkan ulang untuk mengunci kembali.';

        Inertia::flash('status', $message);

        if ($updatedStatus === DocumentStatus::Draft->value) {
            return redirect()
                ->route('documents.index', ['tab' => 'kwitansi'])
                ->with('status', $message);
        }

        return redirect()
            ->route('receipts.edit', $updated)
            ->with('status', $message);
    }

    public function destroy(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('delete', $document);

        $receipt = $this->ensureReceipt($document);

        try {
            $this->drafts->deleteDraft($receipt, $request->user());
        } catch (DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        }

        $message = 'Draft kwitansi dihapus.';
        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.index', ['tab' => 'kwitansi'])
            ->with('status', $message);
    }

    public function finalize(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('finalize', $document);

        $receipt = $this->ensureReceipt($document);

        try {
            if ($this->receipts->needsDirectPayment($receipt)) {
                $result = $this->receipts->finalizeDirect(
                    $receipt,
                    $request->user(),
                    $request->boolean('confirm_similar'),
                );
            } else {
                $result = $this->finalizer->finalize(
                    (int) $receipt->id,
                    (string) $request->user()?->email,
                );
            }
        } catch (SimilarPaymentException $exception) {
            return back()
                ->withErrors(['similar' => $exception->getMessage()])
                ->withInput();
        } catch (PaymentRejectedException $exception) {
            return back()->withErrors(['payment' => $exception->getMessage()]);
        } catch (\InvalidArgumentException|DocumentLockedException $exception) {
            return back()->withErrors(['document' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['document' => 'Kwitansi gagal difinalkan. Silakan coba lagi.']);
        }

        $message = $result->alreadyFinalized
            ? 'Dokumen sudah difinalkan.'
            : 'Kwitansi berhasil difinalkan.';

        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.show', $receipt)
            ->with('status', $message);
    }

    private function ensureReceipt(Document $document): Document
    {
        if ($document->type !== DocumentType::Receipt) {
            abort(404);
        }

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    private function formProps(?Document $document): array
    {
        $includeClientId = $document !== null && $document->client_id !== null
            ? (int) $document->client_id
            : null;
        $clients = $this->clientOptions($includeClientId);
        $profile = $this->profiles->profile();
        $today = $this->dates->issuedOn()->toDateString();

        return [
            'document' => $document !== null ? $this->documentProps($document) : null,
            'type' => DocumentType::Receipt->value,
            'clients' => $clients,
            'defaults' => [
                'issued_on' => $today,
                'notes' => $profile->default_notes,
                'discount' => '0',
            ],
            'categories' => [
                ['value' => 'penjualan_langsung', 'label' => 'Penjualan langsung'],
                ['value' => 'servis_langsung', 'label' => 'Servis langsung'],
            ],
            'itemTypes' => $this->itemTypeOptions(),
            'unitSuggestions' => self::UNIT_SUGGESTIONS,
            'itemSuggestions' => $this->suggestions->descriptions(),
            'today' => $today,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function documentProps(Document $document): array
    {
        $status = $document->status?->value ?? (string) $document->status;
        $summary = $this->drafts->summaryFor($document);
        $items = [];

        foreach ($document->items as $item) {
            $items[] = [
                'id' => (int) $item->id,
                'type' => $item->type?->value ?? (string) $item->type,
                'description' => $item->description,
                'qty' => $this->qtyString($item),
                'unit' => $item->unit,
                'unit_price' => (int) $item->unit_price,
                'position' => (int) $item->position,
            ];
        }

        $detail = $document->receiptDetail;
        $linkedRows = DB::table('receipt_payments')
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
                'invoice.number as invoice_number',
                'invoice.total as invoice_total',
            ]);

        $hasLinked = $linkedRows->isNotEmpty();
        $fromInvoice = $hasLinked && $linkedRows->contains(
            static fn ($row): bool => $row->invoice_id !== null,
        );
        $source = $fromInvoice
            ? 'from_invoice'
            : ($hasLinked ? 'direct_saved' : ($detail !== null ? 'direct' : 'legacy'));

        $linked = [];
        $labels = [];

        if ($fromInvoice) {
            $invoiceRow = $linkedRows->first(static fn ($row): bool => $row->invoice_id !== null);
            $invoiceIdForLabels = (int) $invoiceRow->invoice_id;
            $invoiceTotal = (int) $invoiceRow->invoice_total;

            $allValid = DB::table('payments as p')
                ->where('p.invoice_id', $invoiceIdForLabels)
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

            foreach ($allValid as $payment) {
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

        foreach ($linkedRows as $row) {
            $amount = (int) $row->amount;
            $invoiceId = $row->invoice_id !== null ? (int) $row->invoice_id : null;

            if ($invoiceId !== null) {
                $label = $labels[(int) $row->id] ?? ((bool) $row->is_overpayment ? 'Kelebihan bayar' : 'Pembayaran');
            } else {
                $label = match ((string) $row->category) {
                    'servis_langsung' => 'Servis langsung',
                    'penjualan_langsung' => 'Penjualan langsung',
                    default => 'Pembayaran langsung',
                };
            }

            $linked[] = [
                'id' => (int) $row->id,
                'paid_on' => (string) $row->paid_on,
                'amount' => $amount,
                'method' => (string) $row->method,
                'notes' => $row->notes !== null ? (string) $row->notes : null,
                'label' => $label,
                'invoice_id' => $invoiceId,
                'invoice_number' => $row->invoice_number !== null ? (string) $row->invoice_number : null,
            ];
        }

        $isDraft = $status === DocumentStatus::Draft->value;
        $unlocked = $document->unlocked_at !== null;

        return [
            'id' => (int) $document->id,
            'type' => DocumentType::Receipt->value,
            'number' => $document->number,
            'display_number' => $document->number ?? 'Draft',
            'status' => $status,
            'version' => (int) $document->version,
            'locked' => ! $isDraft && ! $unlocked,
            'is_draft' => $isDraft,
            'is_unlocked' => $unlocked,
            'can_finalize' => $isDraft || $unlocked,
            'can_edit' => $isDraft || $unlocked,
            'can_delete' => $isDraft,
            'source' => $source,
            'subject' => $document->subject,
            'issued_on' => $document->issued_on?->toDateString(),
            'notes' => $document->notes,
            'discount' => (int) $document->discount,
            'total' => (int) $document->total,
            'client_id' => $document->client_id !== null ? (int) $document->client_id : null,
            'contact_id' => $document->contact_id !== null ? (int) $document->contact_id : null,
            'schedule_id' => $document->schedule_id !== null ? (int) $document->schedule_id : null,
            'client' => $document->client !== null ? [
                'id' => (int) $document->client->id,
                'name' => $document->client->name,
            ] : null,
            'receipt_details' => $detail !== null ? [
                'payer_name' => $detail->payer_name,
                'category' => $detail->category,
                'method' => $detail->method,
            ] : null,
            'linked_payments' => $linked,
            'has_linked_payments' => $hasLinked,
            'items' => $items,
            'totals' => [
                'subtotal' => $summary['subtotal'],
                'discount' => $summary['discount'],
                'tax' => $summary['tax'],
                'total' => $summary['total'],
            ],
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

    private function qtyString(DocumentItem $item): string
    {
        $raw = $item->getRawOriginal('qty');
        $text = is_string($raw) ? trim($raw) : (string) $raw;

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '0' : $text;
    }
}

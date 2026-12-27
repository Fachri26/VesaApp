<?php

namespace App\Services\Documents;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryVersionService;
use App\Services\Audit\VersionMismatchException;
use App\Services\Business\BusinessProfileService;
use App\Services\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

class DocumentDraftService
{
    private const RECEIPT_CATEGORIES = ['penjualan_langsung', 'servis_langsung'];

    public function __construct(
        private readonly EntryVersionService $versions,
        private readonly AuditLogger $audit,
        private readonly DocumentCalculator $calculator,
        private readonly DocumentDates $dates,
        private readonly SettingsRepository $settings,
        private readonly BusinessProfileService $profiles,
        private readonly DocumentStateMachine $state,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Document
    {
        $type = (string) $data['type'];
        $profile = $this->profiles->profile();

        return DB::transaction(function () use ($data, $type, $profile, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            if ($type === DocumentType::Receipt->value) {
                return $this->createReceipt($data, $actor, $profile);
            }

            $items = $this->normalizeItems($data['items'] ?? []);
            $discount = (int) ($data['discount'] ?? 0);
            $totals = $this->calculateTotals($items, $discount);
            $isInvoice = $type === DocumentType::Invoice->value;

            $attributes = [
                'type' => $type,
                'number' => null,
                'client_id' => (int) $data['client_id'],
                'contact_id' => $this->nullableId($data['contact_id'] ?? null),
                'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
                'source_quote_id' => null,
                'subject' => $this->nullableString($data['subject'] ?? null),
                'job_location' => $this->nullableString($data['job_location'] ?? null),
                'issued_on' => (string) $data['issued_on'],
                'due_on' => $isInvoice ? (string) $data['due_on'] : null,
                'discount' => $discount,
                'tax_percent' => '0',
                'total' => $totals->total,
                'status' => DocumentStatus::Draft->value,
                'version' => 1,
                'work_completed_on' => $isInvoice ? (string) $data['work_completed_on'] : null,
                'valid_until' => $isInvoice ? null : (string) $data['valid_until'],
                'estimated_days' => $isInvoice ? null : $this->nullableString($data['estimated_days'] ?? null),
                'payment_terms' => $isInvoice
                    ? null
                    : $this->defaultedText($data, 'payment_terms', $profile->default_payment_terms),
                'warranty' => $isInvoice
                    ? null
                    : $this->defaultedText($data, 'warranty', $profile->default_warranty),
                'notes' => $this->defaultedText($data, 'notes', $profile->default_payment_terms),
                'unlocked_at' => null,
                'unlocked_by' => null,
            ];

            $document = new Document($attributes);
            $document->version = 1;
            $document->save();

            $this->insertItems($document, $items, $actor->email);

            $fresh = $this->loadDocument((int) $document->id);
            $snapshot = $this->snapshot($fresh);

            $this->versions->record($fresh, 1, 'admin', null, $snapshot);
            $this->audit->log(
                $actor->email,
                'document.created',
                ['after' => $snapshot],
                'document',
                (int) $fresh->id,
            );

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Document $document, array $data, User $actor): Document
    {
        $expectedVersion = (int) $data['version'];

        return DB::transaction(function () use ($document, $data, $expectedVersion, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new VersionMismatchException('Dokumen tidak ditemukan.', null, null);
            }

            $isDraft = $locked->status === DocumentStatus::Draft;
            $isUnlocked = ! $isDraft && $locked->unlocked_at !== null;

            if (! $isDraft && ! $isUnlocked) {
                throw new DocumentLockedException('Dokumen terkunci. Buka kunci terlebih dahulu untuk menyunting.');
            }

            $currentVersion = (int) $locked->version;

            if ($currentVersion !== $expectedVersion) {
                throw new VersionMismatchException(
                    'Versi dokumen sudah berubah.',
                    $this->snapshot($this->loadDocument((int) $locked->id)),
                    $currentVersion,
                );
            }

            if ($isUnlocked) {
                $this->state->beginEdit((int) $locked->id, $actor->email, 'penyuntingan dokumen terbuka');
            }

            $before = $this->snapshot($this->loadDocument((int) $locked->id));

            if ($locked->type === DocumentType::Receipt) {
                return $this->updateReceipt($locked, $data, $currentVersion, $actor, $before);
            }

            $items = $this->normalizeItems($data['items'] ?? []);
            $discount = (int) ($data['discount'] ?? 0);
            $totals = $this->calculateTotals($items, $discount);
            $isInvoice = $locked->type === DocumentType::Invoice;

            $changes = [
                'client_id' => (int) $data['client_id'],
                'contact_id' => (int) $data['contact_id'],
                'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
                'subject' => $this->nullableString($data['subject'] ?? null),
                'job_location' => $this->nullableString($data['job_location'] ?? null),
                'issued_on' => (string) $data['issued_on'],
                'due_on' => $isInvoice ? (string) $data['due_on'] : null,
                'discount' => $discount,
                'tax_percent' => '0',
                'total' => $totals->total,
                'work_completed_on' => $isInvoice ? (string) $data['work_completed_on'] : null,
                'valid_until' => $isInvoice ? null : (string) $data['valid_until'],
                'estimated_days' => $isInvoice ? null : $this->nullableString($data['estimated_days'] ?? null),
                'notes' => $this->nullableString($data['notes'] ?? null),
            ];

            if (! $isInvoice) {
                $changes['payment_terms'] = $this->nullableString($data['payment_terms'] ?? null);
                $changes['warranty'] = $this->nullableString($data['warranty'] ?? null);
            }
            // Invoice tidak menyunting syarat/garansi lewat form; nilai hasil konversi penawaran dipertahankan.

            $locked->fill($changes);
            $locked->setAttribute('version', $currentVersion + 1);
            $locked->setAttribute('updated_at', CarbonImmutable::now('UTC'));
            $locked->save();

            $this->syncItems($locked, $items, $actor->email);

            return $this->finishUpdate($locked, $currentVersion, $actor, $before);
        });
    }

    public function deleteDraft(Document $document, User $actor): void
    {
        DB::transaction(function () use ($document, $actor): void {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new DocumentLockedException('Dokumen tidak ditemukan.');
            }

            if ($locked->status !== DocumentStatus::Draft) {
                throw new DocumentLockedException('Hanya dokumen Draft yang dapat dihapus.');
            }

            $before = $this->snapshot($this->loadDocument((int) $locked->id));

            $itemIds = DocumentItem::query()
                ->where('document_id', $locked->id)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $this->unlinkExpensesForItems($itemIds, $actor->email, (int) $locked->id);

            // Item dihapus lebih dulu: trigger document_items_guard menolak cascade delete setelah induk hilang.
            DocumentItem::query()->where('document_id', $locked->id)->delete();
            $locked->delete();

            $this->audit->log(
                $actor->email,
                'document.deleted',
                ['before' => $before],
                'document',
                (int) $locked->id,
            );
        });
    }

    public function convertQuoteToInvoice(Document $quote, User $actor): Document
    {
        if ($quote->type !== DocumentType::Quote) {
            throw ValidationException::withMessages([
                'document' => 'Hanya penawaran yang dapat dijadikan invoice.',
            ]);
        }

        if ($this->isQuoteClosed($quote->status)) {
            throw ValidationException::withMessages([
                'document' => 'Penawaran yang ditolak atau kedaluwarsa tidak dapat dijadikan invoice.',
            ]);
        }

        return DB::transaction(function () use ($quote, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($quote->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document || $locked->type !== DocumentType::Quote) {
                throw ValidationException::withMessages([
                    'document' => 'Hanya penawaran yang dapat dijadikan invoice.',
                ]);
            }

            if ($this->isQuoteClosed($locked->status)) {
                throw ValidationException::withMessages([
                    'document' => 'Penawaran yang ditolak atau kedaluwarsa tidak dapat dijadikan invoice.',
                ]);
            }

            $client = Client::query()->findOrFail((int) $locked->client_id);
            $issuedOn = $this->dates->issuedOn();
            $dueOn = $this->dates->dueDate(
                $issuedOn,
                $client->default_due_days,
                (int) $this->settings->get('invoice.due_days'),
            );

            $items = $this->quoteItems($locked);
            $totals = $this->calculateTotals($items, (int) $locked->discount);

            $invoice = new Document([
                'type' => DocumentType::Invoice->value,
                'number' => null,
                'client_id' => (int) $locked->client_id,
                'contact_id' => $locked->contact_id !== null ? (int) $locked->contact_id : null,
                'schedule_id' => $locked->schedule_id !== null ? (int) $locked->schedule_id : null,
                'source_quote_id' => (int) $locked->id,
                'subject' => $locked->subject,
                'job_location' => $locked->job_location,
                'issued_on' => $issuedOn->toDateString(),
                'due_on' => $dueOn->toDateString(),
                'discount' => (int) $locked->discount,
                'tax_percent' => '0',
                'total' => $totals->total,
                'status' => DocumentStatus::Draft->value,
                'version' => 1,
                'work_completed_on' => null,
                'valid_until' => null,
                'estimated_days' => null,
                'payment_terms' => $locked->payment_terms,
                'warranty' => $locked->warranty,
                'notes' => $locked->notes,
                'unlocked_at' => null,
                'unlocked_by' => null,
            ]);
            $invoice->version = 1;
            $invoice->save();

            $this->insertItems($invoice, $items, $actor->email);

            $fresh = $this->loadDocument((int) $invoice->id);
            $snapshot = $this->snapshot($fresh);

            $this->versions->record($fresh, 1, 'admin', null, $snapshot);
            $this->audit->log(
                $actor->email,
                'quote_converted',
                [
                    'quote_id' => (int) $locked->id,
                    'invoice_id' => (int) $fresh->id,
                    'after' => $snapshot,
                ],
                'document',
                (int) $fresh->id,
            );

            return $fresh;
        });
    }

    public function loadDocument(int $documentId): Document
    {
        /** @var Document $document */
        $document = Document::query()
            ->with([
                'client',
                'contact',
                'schedule',
                'receiptDetail',
                'items' => static fn ($query) => $query->orderBy('position')->orderBy('id'),
            ])
            ->findOrFail($documentId);

        return $document;
    }

    /**
     * Ringkasan total dari data tersimpan (dihitung ulang server dengan DocumentCalculator).
     *
     * @return array{subtotal: int, discount: int, tax: int, total: int, lines: list<array{amount: int}>, rounding_delta: int}
     */
    public function summaryFor(Document $document): array
    {
        $items = $this->quoteItems($document);

        if ($document->type === DocumentType::Receipt && $items === []) {
            $total = (int) $document->total;

            return [
                'subtotal' => $total,
                'discount' => 0,
                'tax' => 0,
                'total' => $total,
                'lines' => [],
                'rounding_delta' => 0,
            ];
        }

        $totals = $this->calculator->calculate(
            array_map(static fn (array $item): array => ['qty' => $item['qty'], 'unit_price' => $item['unit_price']], $items),
            (int) $document->discount,
            '0',
        );

        return [
            'subtotal' => $totals->subtotal,
            'discount' => $totals->discount,
            'tax' => $totals->tax,
            'total' => $totals->total,
            'lines' => $totals->lines,
            'rounding_delta' => $totals->roundingDelta,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createReceipt(array $data, User $actor, mixed $profile): Document
    {
        $hasPaymentIds = array_key_exists('payment_ids', $data);
        $paymentIds = $this->normalizeIds($data['payment_ids'] ?? []);

        if ($hasPaymentIds) {
            if ($paymentIds === []) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pilih minimal satu pembayaran.',
                ]);
            }

            return $this->createReceiptFromPayments($data, $paymentIds, $actor, $profile);
        }

        $isDirect = array_key_exists('receipt_details', $data)
            || array_key_exists('payer_name', $data)
            || array_key_exists('category', $data)
            || array_key_exists('method', $data);

        if ($isDirect) {
            $detail = $this->receiptDetailInput($data);
            $this->assertReceiptDetailRequired($detail);
            $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null);

            if ($subject === null) {
                throw ValidationException::withMessages([
                    'subject' => 'Keperluan pembayaran wajib diisi.',
                ]);
            }

            $items = $this->normalizeItems($data['items'] ?? []);
            $discount = $items === [] ? 0 : (int) ($data['discount'] ?? 0);
            $total = $items === []
                ? $this->parseAmount($data['amount'] ?? null)
                : $this->calculateTotals($items, $discount)->total;

            if ($total < 1) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal kwitansi harus lebih dari 0.',
                ]);
            }

            $attributes = [
                'type' => DocumentType::Receipt->value,
                'number' => null,
                'client_id' => $this->nullableId($data['client_id'] ?? null),
                'contact_id' => null,
                'schedule_id' => null,
                'source_quote_id' => null,
                'subject' => $subject,
                'job_location' => null,
                'issued_on' => (string) $data['issued_on'],
                'due_on' => null,
                'discount' => $discount,
                'tax_percent' => '0',
                'total' => $total,
                'status' => DocumentStatus::Draft->value,
                'version' => 1,
                'work_completed_on' => null,
                'valid_until' => null,
                'estimated_days' => null,
                'payment_terms' => null,
                'warranty' => null,
                'notes' => $this->defaultedText($data, 'notes', $profile->default_notes),
                'unlocked_at' => null,
                'unlocked_by' => null,
            ];

            $document = new Document($attributes);
            $document->version = 1;
            $document->save();

            $this->insertItems($document, $items, $actor->email);
            $this->syncReceiptDetail($document, $detail['payer_name'], $detail['category'], $detail['method']);

            return $this->finishCreate($document, $actor);
        }

        // Kwitansi lama (payload berisi klien + item) tetap didukung untuk kompatibilitas.
        $items = $this->normalizeItems($data['items'] ?? []);

        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => 'Tambahkan minimal satu item.',
            ]);
        }

        $discount = (int) ($data['discount'] ?? 0);
        $totals = $this->calculateTotals($items, $discount);
        $clientId = $this->nullableId($data['client_id'] ?? null);

        if ($clientId === null) {
            throw ValidationException::withMessages([
                'client_id' => 'Klien wajib dipilih.',
            ]);
        }

        $attributes = [
            'type' => DocumentType::Receipt->value,
            'number' => null,
            'client_id' => $clientId,
            'contact_id' => $this->nullableId($data['contact_id'] ?? null),
            'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
            'source_quote_id' => null,
            'subject' => $this->nullableString($data['subject'] ?? $data['purpose'] ?? null),
            'job_location' => null,
            'issued_on' => (string) $data['issued_on'],
            'due_on' => null,
            'discount' => $discount,
            'tax_percent' => '0',
            'total' => $totals->total,
            'status' => DocumentStatus::Draft->value,
            'version' => 1,
            'work_completed_on' => null,
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => $this->defaultedText($data, 'notes', $profile->default_notes),
            'unlocked_at' => null,
            'unlocked_by' => null,
        ];

        $document = new Document($attributes);
        $document->version = 1;
        $document->save();

        $this->insertItems($document, $items, $actor->email);

        return $this->finishCreate($document, $actor);
    }

    /**
     * @param  list<int>  $paymentIds
     * @param  array<string, mixed>  $data
     */
    private function createReceiptFromPayments(array $data, array $paymentIds, User $actor, mixed $profile): Document
    {
        // Pembayaran bersifat append-only (tanpa hak UPDATE), jadi serialisasi
        // memakai advisory lock per id pembayaran dengan urutan menaik.
        $lockIds = array_values(array_unique(array_map('intval', $paymentIds)));
        sort($lockIds);

        foreach ($lockIds as $lockId) {
            DB::selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ['payment:'.$lockId],
            );
        }

        $rows = DB::table('payments')
            ->whereIn('id', $paymentIds)
            ->orderBy('id')
            ->get();

        if ($rows->count() !== count($paymentIds)) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Pembayaran tidak ditemukan.',
            ]);
        }

        $this->assertPaymentsReceiptable($rows);

        $invoiceIds = $rows->map(static fn ($row): ?int => $row->invoice_id !== null ? (int) $row->invoice_id : null)
            ->unique()
            ->values();
        $hasInvoice = $invoiceIds->contains(static fn (?int $id): bool => $id !== null);
        $hasDirect = $invoiceIds->contains(static fn (?int $id): bool => $id === null);

        if ($hasInvoice && $hasDirect) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Pembayaran dari invoice dan penjualan langsung tidak dapat dicampur.',
            ]);
        }

        if ($hasInvoice) {
            if ($invoiceIds->count() !== 1) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran harus berasal dari satu invoice.',
                ]);
            }

            $invoice = Document::query()->whereKey((int) $invoiceIds->first())->lockForUpdate()->first();

            if (! $invoice instanceof Document || $invoice->type !== DocumentType::Invoice) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Invoice asal pembayaran tidak ditemukan.',
                ]);
            }

            $clientId = (int) $invoice->client_id;
            $contactId = $invoice->contact_id !== null ? (int) $invoice->contact_id : null;
            $scheduleId = $invoice->schedule_id !== null ? (int) $invoice->schedule_id : null;
            $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null)
                ?? $this->defaultReceiptPurpose($invoice, $rows);
            $detail = [
                'payer_name' => null,
                'category' => null,
                'method' => $this->combinedMethod($rows),
            ];
        } else {
            $clientId = $this->nullableId($data['client_id'] ?? null);
            $contactId = null;
            $scheduleId = null;
            $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null);
            $detail = $this->receiptDetailInput($data);
            $this->assertReceiptDetailRequired($detail);
        }

        $total = 0;

        foreach ($rows as $row) {
            $total += (int) $row->amount;
        }

        if ($total < 1 || $total > Money::MAX_SAFE) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Total kwitansi tidak valid.',
            ]);
        }

        $document = new Document([
            'type' => DocumentType::Receipt->value,
            'number' => null,
            'client_id' => $clientId,
            'contact_id' => $contactId,
            'schedule_id' => $scheduleId,
            'source_quote_id' => null,
            'subject' => $subject,
            'job_location' => null,
            'issued_on' => (string) $data['issued_on'],
            'due_on' => null,
            'discount' => 0,
            'tax_percent' => '0',
            'total' => $total,
            'status' => DocumentStatus::Draft->value,
            'version' => 1,
            'work_completed_on' => null,
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => $this->defaultedText($data, 'notes', $profile->default_notes),
            'unlocked_at' => null,
            'unlocked_by' => null,
        ]);
        $document->version = 1;
        $document->save();

        $this->syncReceiptDetail($document, $detail['payer_name'], $detail['category'], $detail['method']);

        foreach ($paymentIds as $paymentId) {
            DB::table('receipt_payments')->insert([
                'receipt_id' => (int) $document->id,
                'payment_id' => $paymentId,
            ]);
        }

        return $this->finishCreate($document, $actor);
    }

    private function finishCreate(Document $document, User $actor): Document
    {
        $fresh = $this->loadDocument((int) $document->id);
        $snapshot = $this->snapshot($fresh);

        $this->versions->record($fresh, 1, 'admin', null, $snapshot);
        $this->audit->log(
            $actor->email,
            'document.created',
            ['after' => $snapshot],
            'document',
            (int) $fresh->id,
        );

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $before
     */
    private function updateReceipt(Document $locked, array $data, int $currentVersion, User $actor, array $before): Document
    {
        $linkedRows = DB::table('receipt_payments')
            ->join('payments', 'payments.id', '=', 'receipt_payments.payment_id')
            ->where('receipt_payments.receipt_id', $locked->id)
            ->orderBy('payments.id')
            ->get(['payments.id', 'payments.invoice_id']);

        $detail = DB::table('receipt_details')->where('document_id', $locked->id)->first();
        $hasLinked = $linkedRows->isNotEmpty();
        $fromInvoice = $hasLinked
            && $linkedRows->contains(static fn ($row): bool => $row->invoice_id !== null);

        if ($hasLinked) {
            if ($fromInvoice) {
                $changes = [
                    'subject' => $this->nullableString($data['subject'] ?? $data['purpose'] ?? null),
                    'issued_on' => (string) $data['issued_on'],
                    'notes' => $this->nullableString($data['notes'] ?? null),
                ];
            } else {
                $payerName = $this->nullableString($data['payer_name'] ?? $detail?->payer_name);

                if ($payerName === null) {
                    throw ValidationException::withMessages([
                        'payer_name' => 'Nama pemberi wajib diisi.',
                    ]);
                }

                $changes = [
                    'client_id' => array_key_exists('client_id', $data)
                        ? $this->nullableId($data['client_id'])
                        : ($locked->client_id !== null ? (int) $locked->client_id : null),
                    'subject' => $this->nullableString($data['subject'] ?? $data['purpose'] ?? $locked->subject),
                    'issued_on' => (string) $data['issued_on'],
                    'notes' => $this->nullableString($data['notes'] ?? null),
                ];

                $this->syncReceiptDetail($locked, $payerName, $detail?->category, $detail?->method);
            }

            $locked->fill($changes);
            $locked->setAttribute('version', $currentVersion + 1);
            $locked->setAttribute('updated_at', CarbonImmutable::now('UTC'));
            $locked->save();

            return $this->finishUpdate($locked, $currentVersion, $actor, $before);
        }

        if ($detail !== null) {
            $detailInput = $this->receiptDetailInput($data);
            $this->assertReceiptDetailRequired($detailInput);
            $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null);

            if ($subject === null) {
                throw ValidationException::withMessages([
                    'subject' => 'Keperluan pembayaran wajib diisi.',
                ]);
            }

            $items = $this->normalizeItems($data['items'] ?? []);
            $discount = $items === [] ? 0 : (int) ($data['discount'] ?? 0);
            $total = $items === []
                ? $this->parseAmount($data['amount'] ?? null)
                : $this->calculateTotals($items, $discount)->total;

            if ($total < 1) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal kwitansi harus lebih dari 0.',
                ]);
            }

            $changes = [
                'client_id' => $this->nullableId($data['client_id'] ?? null),
                'contact_id' => null,
                'schedule_id' => null,
                'subject' => $subject,
                'issued_on' => (string) $data['issued_on'],
                'discount' => $discount,
                'tax_percent' => '0',
                'total' => $total,
                'notes' => $this->nullableString($data['notes'] ?? null),
            ];

            $locked->fill($changes);
            $locked->setAttribute('version', $currentVersion + 1);
            $locked->setAttribute('updated_at', CarbonImmutable::now('UTC'));
            $locked->save();

            $this->syncItems($locked, $items, $actor->email);
            $this->syncReceiptDetail($locked, $detailInput['payer_name'], $detailInput['category'], $detailInput['method']);

            return $this->finishUpdate($locked, $currentVersion, $actor, $before);
        }

        // Kwitansi lama tanpa receipt_details: sunting seperti draft biasa.
        $items = $this->normalizeItems($data['items'] ?? []);

        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => 'Tambahkan minimal satu item.',
            ]);
        }

        $discount = (int) ($data['discount'] ?? 0);
        $totals = $this->calculateTotals($items, $discount);

        $locked->fill([
            'client_id' => array_key_exists('client_id', $data) && $data['client_id'] !== null
                ? (int) $data['client_id']
                : (int) $locked->client_id,
            'contact_id' => array_key_exists('contact_id', $data)
                ? $this->nullableId($data['contact_id'])
                : ($locked->contact_id !== null ? (int) $locked->contact_id : null),
            'schedule_id' => array_key_exists('schedule_id', $data)
                ? $this->nullableId($data['schedule_id'])
                : ($locked->schedule_id !== null ? (int) $locked->schedule_id : null),
            'subject' => $this->nullableString($data['subject'] ?? $data['purpose'] ?? null),
            'job_location' => null,
            'issued_on' => (string) $data['issued_on'],
            'due_on' => null,
            'discount' => $discount,
            'tax_percent' => '0',
            'total' => $totals->total,
            'work_completed_on' => null,
            'valid_until' => null,
            'estimated_days' => null,
            'payment_terms' => null,
            'warranty' => null,
            'notes' => $this->nullableString($data['notes'] ?? null),
        ]);
        $locked->setAttribute('version', $currentVersion + 1);
        $locked->setAttribute('updated_at', CarbonImmutable::now('UTC'));
        $locked->save();

        $this->syncItems($locked, $items, $actor->email);

        return $this->finishUpdate($locked, $currentVersion, $actor, $before);
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function finishUpdate(Document $locked, int $currentVersion, User $actor, array $before): Document
    {
        $fresh = $this->loadDocument((int) $locked->id);
        $after = $this->snapshot($fresh);
        $diff = $this->diff($before, $after);

        $this->versions->record($fresh, $currentVersion + 1, 'admin', null, $after);
        $this->audit->log(
            $actor->email,
            'document.updated',
            $diff,
            'document',
            (int) $fresh->id,
        );

        return $fresh;
    }

    /**
     * @param  Collection<int, object>  $rows
     */
    private function assertPaymentsReceiptable($rows): void
    {
        foreach ($rows as $row) {
            $paymentId = (int) $row->id;

            if ($row->reversal_of_id !== null) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran pembalik tidak dapat dikwitansi.',
                ]);
            }

            $reversed = DB::table('payments')->where('reversal_of_id', $paymentId)->exists();

            if ($reversed) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran sudah dibalik dan tidak dapat dikwitansi.',
                ]);
            }

            $linked = DB::table('receipt_payments')
                ->join('documents', 'documents.id', '=', 'receipt_payments.receipt_id')
                ->where('receipt_payments.payment_id', $paymentId)
                ->where('documents.type', DocumentType::Receipt->value)
                ->whereIn('documents.status', [DocumentStatus::Draft->value, DocumentStatus::Terbit->value])
                ->exists();

            if ($linked) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran sudah dikwitansi.',
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, object>  $rows
     */
    private function combinedMethod($rows): string
    {
        $methods = $rows
            ->map(static fn ($row): string => trim((string) $row->method))
            ->unique()
            ->values();

        return $methods->count() === 1 ? (string) $methods->first() : 'Campuran';
    }

    /**
     * @param  Collection<int, object>  $rows
     */
    private function defaultReceiptPurpose(Document $invoice, $rows): string
    {
        $invoiceNumber = $invoice->number !== null && trim((string) $invoice->number) !== ''
            ? (string) $invoice->number
            : 'Draft';
        $selected = $rows->map(static fn ($row): int => (int) $row->id)->all();

        $allValid = DB::table('payments as p')
            ->where('p.invoice_id', (int) $invoice->id)
            ->whereNull('p.reversal_of_id')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('payments as rev')
                    ->whereColumn('rev.reversal_of_id', 'p.id');
            })
            ->orderBy('p.paid_on')
            ->orderBy('p.id')
            ->get(['p.id', 'p.amount']);

        $cumulative = 0;
        $settles = false;

        foreach ($allValid as $payment) {
            $cumulative += (int) $payment->amount;

            if (in_array((int) $payment->id, $selected, true) && $cumulative >= (int) $invoice->total) {
                $settles = true;
            }
        }

        return ($settles ? 'Pelunasan' : 'DP').' pembayaran invoice '.$invoiceNumber;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{payer_name: ?string, category: ?string, method: ?string}
     */
    private function receiptDetailInput(array $data): array
    {
        $raw = is_array($data['receipt_details'] ?? null) ? $data['receipt_details'] : $data;

        return [
            'payer_name' => $this->nullableString($raw['payer_name'] ?? null),
            'category' => $this->nullableString($raw['category'] ?? null),
            'method' => $this->nullableString($raw['method'] ?? null),
        ];
    }

    /**
     * @param  array{payer_name: ?string, category: ?string, method: ?string}  $detail
     */
    private function assertReceiptDetailRequired(array $detail): void
    {
        $errors = [];

        if ($detail['payer_name'] === null) {
            $errors['payer_name'] = 'Nama pemberi wajib diisi.';
        }

        if ($detail['category'] === null || ! in_array($detail['category'], self::RECEIPT_CATEGORIES, true)) {
            $errors['category'] = 'Kategori kwitansi tidak dikenal.';
        }

        if ($detail['method'] === null) {
            $errors['method'] = 'Metode pembayaran wajib diisi.';
        } elseif (mb_strlen($detail['method']) > 50) {
            $errors['method'] = 'Metode pembayaran maksimal 50 karakter.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function syncReceiptDetail(Document $document, ?string $payerName, ?string $category, ?string $method): void
    {
        $now = CarbonImmutable::now('UTC');
        $exists = DB::table('receipt_details')->where('document_id', $document->id)->exists();

        if ($exists) {
            DB::table('receipt_details')->where('document_id', $document->id)->update([
                'payer_name' => $payerName,
                'category' => $category,
                'method' => $method,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('receipt_details')->insert([
            'document_id' => $document->id,
            'payer_name' => $payerName,
            'category' => $category,
            'method' => $method,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function parseAmount(mixed $value): int
    {
        if (is_int($value)) {
            $digits = (string) $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $digits = trim($value);
        } else {
            throw ValidationException::withMessages([
                'amount' => 'Nominal kwitansi wajib diisi berupa angka bulat rupiah.',
            ]);
        }

        if (strlen(ltrim($digits, '0')) > 15) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal kwitansi melebihi batas aman.',
            ]);
        }

        $amount = (int) $digits;

        if ($amount < 1) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal kwitansi harus lebih dari 0.',
            ]);
        }

        if ($amount > Money::MAX_SAFE) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal kwitansi melebihi batas aman.',
            ]);
        }

        return $amount;
    }

    /**
     * @return list<int>
     */
    private function normalizeIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function isQuoteClosed(DocumentStatus $status): bool
    {
        return $status === DocumentStatus::Ditolak || $status === DocumentStatus::Kedaluwarsa;
    }

    /**
     * Item mentah dari DB (qty tetap teks desimal, bukan float hasil cast model).
     *
     * @return list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>
     */
    private function quoteItems(Document $document): array
    {
        return DB::table('document_items')
            ->where('document_id', $document->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn ($row): array => [
                'id' => null,
                'type' => (string) $row->type,
                'description' => (string) $row->description,
                'qty' => $this->normalizeQty((string) $row->qty),
                'unit' => $row->unit !== null ? (string) $row->unit : null,
                'unit_price' => (int) $row->unit_price,
                'position' => (int) $row->position,
            ])
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @return list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int, expense_ids: list<int>}>
     */
    private function normalizeItems(array $raw): array
    {
        $items = [];
        $seenExpenseIds = [];

        foreach (array_values($raw) as $position => $item) {
            $expenseIds = $this->normalizeIds($item['expense_ids'] ?? []);

            foreach ($expenseIds as $expenseId) {
                if (isset($seenExpenseIds[$expenseId])) {
                    throw ValidationException::withMessages([
                        'items' => 'Pengeluaran yang sama tidak dapat ditautkan ke lebih dari satu item.',
                    ]);
                }

                $seenExpenseIds[$expenseId] = true;
            }

            $items[] = [
                'id' => isset($item['id']) && $item['id'] !== '' && $item['id'] !== null ? (int) $item['id'] : null,
                'type' => (string) $item['type'],
                'description' => trim((string) $item['description']),
                'qty' => $this->normalizeQty((string) $item['qty']),
                'unit' => $this->nullableString($item['unit'] ?? null),
                'unit_price' => (int) $item['unit_price'],
                'position' => $position,
                'expense_ids' => $expenseIds,
            ];
        }

        return $items;
    }

    /**
     * @param  list<array{qty: string, unit_price: int}>  $items
     */
    private function calculateTotals(array $items, int $discount): DocumentTotals
    {
        try {
            return $this->calculator->calculate(
                array_map(static fn (array $item): array => [
                    'qty' => $item['qty'],
                    'unit_price' => $item['unit_price'],
                ], $items),
                $discount,
                '0',
            );
        } catch (InvalidArgumentException|OverflowException $exception) {
            $field = str_contains($exception->getMessage(), 'Diskon') ? 'discount' : 'items';

            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
    }

    /**
     * @param  list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int, expense_ids?: list<int>}>  $items
     */
    private function insertItems(Document $document, array $items, string $actorEmail): void
    {
        foreach ($items as $item) {
            $created = DocumentItem::query()->create([
                'document_id' => $document->id,
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ]);

            $this->linkItemExpenses($document, (int) $created->id, $item['expense_ids'] ?? [], $actorEmail);
        }
    }

    /**
     * @param  list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int, expense_ids?: list<int>}>  $items
     */
    private function syncItems(Document $document, array $items, string $actorEmail): void
    {
        $existing = DocumentItem::query()
            ->where('document_id', $document->id)
            ->get()
            ->keyBy('id');

        $requestedIds = collect($items)
            ->pluck('id')
            ->filter(static fn ($id): bool => $id !== null)
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $removed = $existing->keys()
            ->map(static fn ($id): int => (int) $id)
            ->diff($requestedIds)
            ->values()
            ->all();

        if ($removed !== []) {
            $this->unlinkExpensesForItems($removed, $actorEmail, (int) $document->id);

            DocumentItem::query()
                ->where('document_id', $document->id)
                ->whereIn('id', $removed)
                ->delete();
        }

        foreach ($items as $item) {
            $attributes = [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ];

            $itemId = $item['id'];

            if ($itemId !== null && $existing->has($itemId)) {
                $row = $existing->get($itemId);
                $row->fill($attributes);
                $row->save();
                $this->linkItemExpenses($document, $itemId, $item['expense_ids'] ?? [], $actorEmail);
            } else {
                $created = DocumentItem::query()->create($attributes + ['document_id' => $document->id]);
                $this->linkItemExpenses($document, (int) $created->id, $item['expense_ids'] ?? [], $actorEmail);
            }
        }
    }

    /**
     * @param  list<int>  $expenseIds
     */
    private function linkItemExpenses(Document $document, int $itemId, array $expenseIds, string $actorEmail): void
    {
        if ($document->type === DocumentType::Receipt) {
            return;
        }

        $ids = $this->normalizeIds($expenseIds);

        $current = DB::table('expenses')
            ->where('document_item_id', $itemId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'document_item_id', 'deleted_at']);

        foreach ($current as $linkedRow) {
            $linkedId = (int) $linkedRow->id;

            if (in_array($linkedId, $ids, true) || $linkedRow->deleted_at !== null) {
                continue;
            }

            DB::table('expenses')
                ->where('id', $linkedId)
                ->update([
                    'document_item_id' => null,
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);

            $this->audit->log(
                $actorEmail,
                'expense_unlinked',
                [
                    'expense_id' => $linkedId,
                    'document_id' => (int) $document->id,
                    'document_item_id' => $itemId,
                    'before' => ['document_item_id' => $itemId],
                    'after' => ['document_item_id' => null],
                ],
                'expense',
                $linkedId,
            );
        }

        if ($ids === []) {
            return;
        }

        $rows = DB::table('expenses')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'code', 'category_id', 'client_id', 'schedule_id', 'document_item_id', 'deleted_at']);

        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }

        $categoryIds = collect($byId)->pluck('category_id')->filter()->unique()->values()->all();
        $categoryNames = $categoryIds === []
            ? []
            : DB::table('expense_categories')->whereIn('id', $categoryIds)->pluck('name', 'id')->all();

        $scheduleIds = collect($byId)->pluck('schedule_id')->filter()->unique()->values()->all();
        $scheduleClients = $scheduleIds === []
            ? []
            : DB::table('schedules')
                ->whereIn('id', $scheduleIds)
                ->whereNull('deleted_at')
                ->pluck('client_id', 'id')
                ->all();

        $documentClientId = $document->client_id !== null ? (int) $document->client_id : null;

        foreach ($ids as $id) {
            if (! isset($byId[$id])) {
                throw ValidationException::withMessages([
                    'items' => 'Pengeluaran yang dipilih tidak ditemukan atau sudah dihapus.',
                ]);
            }

            $row = $byId[$id];

            if ((int) ($row->document_item_id ?? 0) === $itemId) {
                continue;
            }

            if ($row->deleted_at !== null) {
                throw ValidationException::withMessages([
                    'items' => "Pengeluaran {$row->code} sudah dihapus.",
                ]);
            }

            if ($row->document_item_id !== null) {
                throw ValidationException::withMessages([
                    'items' => "Pengeluaran {$row->code} sudah tertaut ke item lain.",
                ]);
            }

            $categoryName = mb_strtolower((string) ($categoryNames[(int) $row->category_id] ?? ''));

            if ($categoryName !== 'sparepart') {
                throw ValidationException::withMessages([
                    'items' => "Pengeluaran {$row->code} bukan kategori sparepart dan tidak dapat ditagihkan.",
                ]);
            }

            $resolvedClientId = $row->client_id !== null
                ? (int) $row->client_id
                : ($row->schedule_id !== null && isset($scheduleClients[(int) $row->schedule_id])
                    ? (int) $scheduleClients[(int) $row->schedule_id]
                    : null);

            if ($resolvedClientId === null) {
                throw ValidationException::withMessages([
                    'items' => "Pengeluaran {$row->code} belum terhubung ke klien atau jadwal.",
                ]);
            }

            if ($documentClientId === null || $resolvedClientId !== $documentClientId) {
                throw ValidationException::withMessages([
                    'items' => "Pengeluaran {$row->code} harus milik klien yang sama dengan dokumen.",
                ]);
            }

            DB::table('expenses')
                ->where('id', $id)
                ->update([
                    'document_item_id' => $itemId,
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);

            $this->audit->log(
                $actorEmail,
                'expense_linked',
                [
                    'expense_id' => $id,
                    'document_id' => (int) $document->id,
                    'document_item_id' => $itemId,
                    'before' => ['document_item_id' => null],
                    'after' => ['document_item_id' => $itemId],
                ],
                'expense',
                $id,
            );
        }
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function unlinkExpensesForItems(array $itemIds, string $actorEmail, ?int $documentId = null): void
    {
        if ($itemIds === []) {
            return;
        }

        $rows = DB::table('expenses')
            ->whereIn('document_item_id', $itemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'document_item_id']);

        foreach ($rows as $row) {
            $expenseId = (int) $row->id;
            $previousItemId = (int) $row->document_item_id;
            $resolvedDocumentId = $documentId ?? DB::table('document_items')
                ->where('id', $previousItemId)
                ->value('document_id');

            DB::table('expenses')
                ->where('id', $expenseId)
                ->update([
                    'document_item_id' => null,
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);

            $this->audit->log(
                $actorEmail,
                'expense_unlinked',
                [
                    'expense_id' => $expenseId,
                    'document_id' => $resolvedDocumentId !== null ? (int) $resolvedDocumentId : null,
                    'document_item_id' => $previousItemId,
                    'before' => ['document_item_id' => $previousItemId],
                    'after' => ['document_item_id' => null],
                ],
                'expense',
                $expenseId,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Document $document): array
    {
        $items = $this->quoteItems($document);
        $type = $document->type?->value ?? (string) $document->type;
        $receipt = null;

        if ($type === DocumentType::Receipt->value) {
            $detail = DB::table('receipt_details')->where('document_id', $document->id)->first();
            $paymentIds = DB::table('receipt_payments')
                ->where('receipt_id', $document->id)
                ->orderBy('payment_id')
                ->pluck('payment_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $receipt = [
                'payer_name' => $detail?->payer_name,
                'category' => $detail?->category,
                'method' => $detail?->method,
                'payment_ids' => $paymentIds,
            ];
        }

        return [
            'type' => $type,
            'number' => $document->number,
            'client_id' => $document->client_id !== null ? (int) $document->client_id : null,
            'contact_id' => $document->contact_id !== null ? (int) $document->contact_id : null,
            'schedule_id' => $document->schedule_id !== null ? (int) $document->schedule_id : null,
            'source_quote_id' => $document->source_quote_id !== null ? (int) $document->source_quote_id : null,
            'subject' => $document->subject,
            'job_location' => $document->job_location,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'discount' => (int) $document->discount,
            'tax_percent' => '0',
            'total' => (int) $document->total,
            'status' => $document->status?->value ?? (string) $document->status,
            'version' => (int) $document->version,
            'work_completed_on' => $document->work_completed_on?->toDateString(),
            'valid_until' => $document->valid_until?->toDateString(),
            'estimated_days' => $document->estimated_days,
            'payment_terms' => $document->payment_terms,
            'warranty' => $document->warranty,
            'notes' => $document->notes,
            'items' => array_map(static fn (array $item): array => [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ], $items),
            'receipt' => $receipt,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $diff = [];

        foreach ($after as $field => $value) {
            $from = $before[$field] ?? null;

            if ($from !== $value || ! array_key_exists($field, $before)) {
                $diff[$field] = [
                    'from' => $from,
                    'to' => $value,
                ];
            }
        }

        return $diff;
    }

    private function normalizeQty(string $qty): string
    {
        $text = trim($qty);

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        $text = ltrim($text, '0');

        if ($text === '' || $text[0] === '.') {
            $text = '0'.$text;
        }

        return $text;
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function defaultedText(array $data, string $key, ?string $default): ?string
    {
        if (! array_key_exists($key, $data)) {
            return $this->nullableString($default);
        }

        return $this->nullableString($data[$key]);
    }
}

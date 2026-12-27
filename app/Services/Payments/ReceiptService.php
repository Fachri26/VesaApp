<?php

namespace App\Services\Payments;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\DocumentDraftService;
use App\Services\Documents\DocumentFinalizer;
use App\Services\Documents\DocumentStateMachine;
use App\Services\Documents\FinalizeResult;
use App\Services\Documents\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ReceiptService
{
    private const CATEGORIES = ['penjualan_langsung', 'servis_langsung'];

    public function __construct(
        private readonly DocumentDraftService $drafts,
        private readonly DocumentFinalizer $finalizer,
        private readonly PaymentService $payments,
        private readonly DocumentStateMachine $state,
        private readonly DocumentDates $dates,
    ) {}

    /**
     * Pembayaran yang belum dibalik, bukan pembalik, dan belum dirujuk kwitansi aktif
     * (Draft atau Terbit). Pembayaran dari kwitansi Dibatalkan tersedia kembali.
     *
     * @return list<array{id: int, invoice_id: int|null, paid_on: string, amount: int, method: string, category: string|null, notes: string|null, is_overpayment: bool, label: string, created_at: string|null}>
     */
    public function receiptablePayments(?int $invoiceId = null): array
    {
        $invoiceTotal = null;

        if ($invoiceId !== null) {
            $invoiceTotal = (int) (DB::table('documents')
                ->where('id', $invoiceId)
                ->where('type', DocumentType::Invoice->value)
                ->value('total') ?? 0);
        }

        $rows = $this->baseReceiptableQuery()
            ->when(
                $invoiceId !== null,
                fn ($query) => $query->where('p.invoice_id', $invoiceId),
                fn ($query) => $query->whereNull('p.invoice_id'),
            )
            ->orderBy('p.paid_on')
            ->orderBy('p.id')
            ->get([
                'p.id',
                'p.invoice_id',
                'p.paid_on',
                'p.amount',
                'p.method',
                'p.category',
                'p.notes',
                'p.is_overpayment',
                'p.created_at',
            ]);

        $result = [];
        $cumulative = 0;

        foreach ($rows as $row) {
            $amount = (int) $row->amount;
            $isOverpayment = (bool) $row->is_overpayment;
            $label = 'Pembayaran';

            if ($invoiceTotal !== null) {
                if ($isOverpayment) {
                    $label = 'Kelebihan bayar';
                } elseif ($cumulative === 0 && $amount < $invoiceTotal) {
                    $label = 'DP';
                    $cumulative += $amount;
                } else {
                    $label = 'Pelunasan';
                    $cumulative += $amount;
                }
            }

            $result[] = [
                'id' => (int) $row->id,
                'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                'paid_on' => CarbonImmutable::parse((string) $row->paid_on, DocumentDates::TIMEZONE)->toDateString(),
                'amount' => $amount,
                'method' => (string) $row->method,
                'category' => $row->category !== null ? (string) $row->category : null,
                'notes' => $row->notes !== null ? (string) $row->notes : null,
                'is_overpayment' => $isOverpayment,
                'label' => $label,
                'created_at' => $row->created_at !== null
                    ? CarbonImmutable::parse((string) $row->created_at)->utc()->format('Y-m-d\TH:i:s\Z')
                    : null,
            ];
        }

        return $result;
    }

    /**
     * Menyusun payload Draft kwitansi dari pembayaran invoice yang dipilih.
     *
     * @param  array<int, mixed>  $paymentIds
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepareFromPayments(int $invoiceId, array $paymentIds, array $data = []): array
    {
        $ids = $this->normalizeIds($paymentIds);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Pilih minimal satu pembayaran.',
            ]);
        }

        $invoice = Document::query()->find($invoiceId);

        if (! $invoice instanceof Document || $invoice->type !== DocumentType::Invoice) {
            throw ValidationException::withMessages([
                'invoice_id' => 'Invoice tidak ditemukan.',
            ]);
        }

        $rows = DB::table('payments')->whereIn('id', $ids)->orderBy('id')->get();

        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Pembayaran tidak ditemukan.',
            ]);
        }

        foreach ($rows as $row) {
            if ($row->invoice_id === null || (int) $row->invoice_id !== $invoiceId) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran harus berasal dari invoice yang dipilih.',
                ]);
            }
        }

        $receiptable = collect($this->receiptablePayments($invoiceId))->keyBy('id');

        foreach ($ids as $id) {
            if (! $receiptable->has($id)) {
                throw ValidationException::withMessages([
                    'payment_ids' => 'Pembayaran sudah dikwitansi atau tidak dapat dikwitansi.',
                ]);
            }
        }

        $issuedOn = $this->resolveIssuedOn($data['issued_on'] ?? null);
        $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null);

        $payload = [
            'type' => DocumentType::Receipt->value,
            'payment_ids' => $ids,
            'client_id' => $invoice->client_id !== null ? (int) $invoice->client_id : null,
            'contact_id' => $invoice->contact_id !== null ? (int) $invoice->contact_id : null,
            'schedule_id' => $invoice->schedule_id !== null ? (int) $invoice->schedule_id : null,
            'issued_on' => $issuedOn,
            'subject' => $subject ?? $this->defaultPurpose($invoice, $ids),
        ];

        $notes = $this->nullableString($data['notes'] ?? null);

        if ($notes !== null) {
            $payload['notes'] = $notes;
        }

        return $payload;
    }

    /**
     * Menyusun payload Draft kwitansi langsung (tanpa invoice).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepareDirect(array $data): array
    {
        $payerName = $this->nullableString($data['payer_name'] ?? null);
        $category = $this->nullableString($data['category'] ?? null);
        $method = $this->nullableString($data['method'] ?? null);
        $subject = $this->nullableString($data['subject'] ?? $data['purpose'] ?? null);

        $errors = [];

        if ($payerName === null) {
            $errors['payer_name'] = 'Nama pemberi wajib diisi.';
        } elseif (mb_strlen($payerName) > 2000) {
            $errors['payer_name'] = 'Nama pemberi maksimal 2000 karakter.';
        }

        if ($category === null || ! in_array($category, self::CATEGORIES, true)) {
            $errors['category'] = 'Kategori kwitansi tidak dikenal.';
        }

        if ($method === null) {
            $errors['method'] = 'Metode pembayaran wajib diisi.';
        } elseif (mb_strlen($method) > 50) {
            $errors['method'] = 'Metode pembayaran maksimal 50 karakter.';
        }

        if ($subject === null) {
            $errors['subject'] = 'Keperluan pembayaran wajib diisi.';
        } elseif (mb_strlen($subject) > 2000) {
            $errors['subject'] = 'Keperluan pembayaran maksimal 2000 karakter.';
        }

        $clientId = null;

        if (isset($data['client_id']) && $data['client_id'] !== '' && $data['client_id'] !== null) {
            if (! is_numeric($data['client_id']) || (int) $data['client_id'] < 1) {
                $errors['client_id'] = 'Klien tidak ditemukan.';
            } else {
                $clientId = (int) $data['client_id'];
            }
        }

        $notes = array_key_exists('notes', $data) ? $this->nullableString($data['notes']) : null;

        if ($notes !== null && mb_strlen($notes) > 5000) {
            $errors['notes'] = 'Catatan maksimal 5000 karakter.';
        }

        $items = $this->normalizeItems($data['items'] ?? [], $errors);
        $discount = 0;
        $amount = null;

        if ($items === []) {
            try {
                $amount = $this->parseAmount($data['amount'] ?? null);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $errors[$field] = (string) ($messages[0] ?? 'Nominal kwitansi tidak valid.');
                }
            }
        } else {
            $rawDiscount = $data['discount'] ?? 0;

            if (is_int($rawDiscount)) {
                $discount = $rawDiscount;
            } elseif (is_string($rawDiscount) && preg_match('/^\d+$/', trim($rawDiscount)) === 1) {
                $discount = (int) trim($rawDiscount);
            } else {
                $errors['discount'] = 'Diskon harus berupa rupiah bulat.';
            }

            if ($discount < 0 || $discount > Money::MAX_SAFE) {
                $errors['discount'] = 'Diskon tidak valid.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $payload = [
            'type' => DocumentType::Receipt->value,
            'issued_on' => $this->resolveIssuedOn($data['issued_on'] ?? null),
            'client_id' => $clientId,
            'payer_name' => $payerName,
            'category' => $category,
            'method' => $method,
            'subject' => $subject,
            'discount' => $discount,
            'items' => $items,
        ];

        if ($items === []) {
            $payload['amount'] = $amount;
        }

        if ($notes !== null) {
            $payload['notes'] = $notes;
        }

        return $payload;
    }

    /**
     * Menyimpan Draft kwitansi (dari pembayaran atau langsung).
     * Untuk kwitansi dari pembayaran, DocumentDraftService mengambil advisory
     * lock per pembayaran dan memeriksa ulang status dapat-dikwitansi.
     *
     * @param  array<string, mixed>  $payload
     */
    public function saveDraft(array $payload, User $actor): Document
    {
        if (($payload['type'] ?? null) !== DocumentType::Receipt->value) {
            throw new InvalidArgumentException('Payload bukan kwitansi.');
        }

        return $this->drafts->create($payload, $actor);
    }

    public function needsDirectPayment(Document $document): bool
    {
        if ($document->type !== DocumentType::Receipt) {
            return false;
        }

        $status = $document->status?->value ?? (string) $document->status;

        if ($status !== DocumentStatus::Draft->value) {
            return false;
        }

        $hasDetail = DB::table('receipt_details')->where('document_id', $document->id)->exists();

        if (! $hasDetail) {
            return false;
        }

        return ! DB::table('receipt_payments')->where('receipt_id', $document->id)->exists();
    }

    /**
     * Finalisasi kwitansi langsung dalam satu transaksi luar:
     * catat pembayaran penjualan langsung -> finalisasi dokumen (savepoint) -> commit.
     * Bila finalisasi gagal, pembayaran, nomor, snapshot, dan PDF ikut dibatalkan.
     */
    public function finalizeDirect(Document $receipt, User|string $actor, bool $confirmSimilar = false): FinalizeResult
    {
        $actorEmail = $actor instanceof User ? trim((string) $actor->email) : trim($actor);

        if ($actorEmail === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        return DB::transaction(function () use ($receipt, $actor, $actorEmail, $confirmSimilar): FinalizeResult {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($receipt->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new InvalidArgumentException('Dokumen tidak ditemukan.');
            }

            if ($locked->type !== DocumentType::Receipt) {
                throw new InvalidArgumentException('Dokumen bukan kwitansi.');
            }

            $status = $locked->status?->value ?? (string) $locked->status;

            if ($status !== DocumentStatus::Draft->value) {
                throw new InvalidArgumentException('Kwitansi langsung hanya dapat difinalkan dari status Draft.');
            }

            $detail = DB::table('receipt_details')->where('document_id', $locked->id)->first();

            if ($detail === null) {
                throw new InvalidArgumentException('Kwitansi ini bukan kwitansi langsung.');
            }

            $linked = DB::table('receipt_payments')->where('receipt_id', $locked->id)->exists();

            if ($linked) {
                return $this->finalizer->finalize((int) $locked->id, $actorEmail);
            }

            $payerName = trim((string) ($detail->payer_name ?? ''));
            $category = trim((string) ($detail->category ?? ''));
            $method = trim((string) ($detail->method ?? ''));

            if ($payerName === '' || ! in_array($category, self::CATEGORIES, true) || $method === '') {
                throw new InvalidArgumentException('Data kwitansi langsung belum lengkap.');
            }

            $total = (int) $locked->total;

            if ($total < 1 || $total > Money::MAX_SAFE) {
                throw new InvalidArgumentException('Total kwitansi tidak valid.');
            }

            $issuedOn = $locked->issued_on?->toDateString()
                ?? CarbonImmutable::now(DocumentDates::TIMEZONE)->toDateString();
            $notes = $locked->notes;
            $paymentNotes = is_string($notes) && trim($notes) !== '' && mb_strlen(trim($notes)) <= 500
                ? trim($notes)
                : null;

            $payment = $this->payments->recordDirectSale(
                $issuedOn,
                $total,
                $method,
                $category,
                $paymentNotes,
                $actor,
                $confirmSimilar,
            );

            DB::table('receipt_payments')->insert([
                'receipt_id' => (int) $locked->id,
                'payment_id' => (int) $payment->id,
            ]);

            return $this->finalizer->finalize((int) $locked->id, $actorEmail);
        });
    }

    public function cancel(Document $receipt, string $reason, User|string $actor): Document
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan pembatalan wajib diisi.',
            ]);
        }

        $actorEmail = $actor instanceof User ? trim((string) $actor->email) : trim($actor);

        if ($actorEmail === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        if ($receipt->type !== DocumentType::Receipt) {
            throw new InvalidArgumentException('Dokumen bukan kwitansi.');
        }

        $this->state->transition(
            (int) $receipt->id,
            DocumentStatus::Dibatalkan->value,
            $actorEmail,
            $cleanReason,
        );

        return $this->drafts->loadDocument((int) $receipt->id);
    }

    public function hasLinkedPayments(Document $receipt): bool
    {
        return DB::table('receipt_payments')->where('receipt_id', $receipt->id)->exists();
    }

    private function baseReceiptableQuery()
    {
        return DB::table('payments as p')
            ->whereNull('p.reversal_of_id')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('payments as rev')
                    ->whereColumn('rev.reversal_of_id', 'p.id');
            })
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('receipt_payments as rp')
                    ->join('documents as d', 'd.id', '=', 'rp.receipt_id')
                    ->whereColumn('rp.payment_id', 'p.id')
                    ->where('d.type', DocumentType::Receipt->value)
                    ->whereIn('d.status', [DocumentStatus::Draft->value, DocumentStatus::Terbit->value]);
            });
    }

    /**
     * @param  list<int>  $selectedIds
     */
    private function defaultPurpose(Document $invoice, array $selectedIds): string
    {
        $invoiceNumber = $invoice->number !== null && trim((string) $invoice->number) !== ''
            ? (string) $invoice->number
            : 'Draft';

        $rows = DB::table('payments as p')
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

        foreach ($rows as $row) {
            $cumulative += (int) $row->amount;

            if (in_array((int) $row->id, $selectedIds, true) && $cumulative >= (int) $invoice->total) {
                $settles = true;
            }
        }

        return ($settles ? 'Pelunasan' : 'DP').' pembayaran invoice '.$invoiceNumber;
    }

    private function resolveIssuedOn(mixed $value): string
    {
        $today = CarbonImmutable::now(DocumentDates::TIMEZONE)->toDateString();

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $today;
        }

        $text = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            throw ValidationException::withMessages([
                'issued_on' => 'Tanggal dokumen harus berformat YYYY-MM-DD.',
            ]);
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $text, DocumentDates::TIMEZONE);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'issued_on' => 'Tanggal dokumen tidak valid.',
            ]);
        }

        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw ValidationException::withMessages([
                'issued_on' => 'Tanggal dokumen tidak valid.',
            ]);
        }

        return $text;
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
     * @param  array<int, mixed>  $raw
     * @param  array<string, string>  $errors
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $raw, array &$errors): array
    {
        if ($raw === []) {
            return [];
        }

        if (count($raw) > 200) {
            $errors['items'] = 'Jumlah item maksimal 200 baris.';

            return [];
        }

        $items = [];

        foreach (array_values($raw) as $index => $item) {
            if (! is_array($item)) {
                $errors["items.{$index}"] = 'Item tidak valid.';

                continue;
            }

            $type = (string) ($item['type'] ?? '');
            $description = trim((string) ($item['description'] ?? ''));
            $qty = trim((string) ($item['qty'] ?? ''));
            $unitPrice = $item['unit_price'] ?? null;

            if (! in_array($type, ItemType::values(), true)) {
                $errors["items.{$index}.type"] = 'Tipe item tidak dikenal.';
            }

            if ($description === '') {
                $errors["items.{$index}.description"] = 'Uraian item wajib diisi.';
            }

            if (preg_match('/^\d+(?:\.\d{1,3})?$/', $qty) !== 1) {
                $errors["items.{$index}.qty"] = 'Jumlah harus berupa angka lebih dari 0 dengan maksimal 3 angka desimal.';
            } else {
                try {
                    if (Money::parseScaled($qty, 3) <= 0) {
                        $errors["items.{$index}.qty"] = 'Jumlah harus lebih besar dari 0.';
                    }
                } catch (\Throwable) {
                    $errors["items.{$index}.qty"] = 'Jumlah tidak valid.';
                }
            }

            if (is_int($unitPrice)) {
                $price = $unitPrice;
            } elseif (is_string($unitPrice) && preg_match('/^\d+$/', trim($unitPrice)) === 1) {
                $price = (int) trim($unitPrice);
            } else {
                $price = null;
            }

            if ($price === null || $price < 0 || $price > Money::MAX_SAFE) {
                $errors["items.{$index}.unit_price"] = 'Harga satuan harus berupa rupiah bulat.';
                $price = 0;
            }

            $unit = $item['unit'] ?? null;
            $unit = $unit === null ? null : trim((string) $unit);

            $items[] = [
                'id' => null,
                'type' => $type,
                'description' => $description,
                'qty' => $qty,
                'unit' => $unit === '' ? null : $unit,
                'unit_price' => $price,
                'position' => $index,
            ];
        }

        return $items;
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $result = [];

        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $result[] = (int) $id;
            }
        }

        return array_values(array_unique($result));
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}

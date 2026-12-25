<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Services\Business\BusinessProfileService;
use App\Services\Payments\PaymentLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Menyusun payload snapshot beku yang dipakai untuk PDF final dan arsip.
 * Skema payload mengikuti kontrak PdfPayloadBuilder (T-046).
 */
class SnapshotBuilder
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        private readonly DocumentCalculator $calculator,
        private readonly Terbilang $terbilang,
        private readonly BusinessProfileService $profiles,
        private readonly PaymentLedger $ledger,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(
        int $documentId,
        ?string $number = null,
        ?string $status = null,
        ?string $watermark = null,
    ): array {
        $document = Document::query()
            ->with(['client', 'contact'])
            ->findOrFail($documentId);

        $type = $document->type?->value ?? (string) $document->type;
        $taxPercent = $this->normalizeDecimal($document->getRawOriginal('tax_percent'));
        $rawItems = $this->rawItems($documentId);

        $totals = $this->calculator->calculate(
            array_map(static fn (array $item): array => [
                'qty' => $item['qty'],
                'unit_price' => $item['unit_price'],
            ], $rawItems),
            (int) $document->discount,
            $taxPercent,
        );

        $items = [];

        foreach ($rawItems as $index => $item) {
            $items[] = [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'amount' => $totals->lines[$index]['amount'] ?? 0,
                'position' => $item['position'],
            ];
        }

        $statusValue = $status ?? ($document->status?->value ?? (string) $document->status);
        $numberValue = $number ?? $document->number;
        $profile = $this->profiles->profile();

        $payments = [];
        $net = 0;

        if ($type === DocumentType::Invoice->value) {
            $net = $this->ledger->net($documentId);
            $payments = $this->invoicePayments($documentId, $totals->total);
        } elseif ($type === DocumentType::Receipt->value) {
            $net = $totals->total;
        }

        $remaining = $type === DocumentType::Quote->value
            ? 0
            : max(0, $totals->total - $net);

        $receipt = [];

        if ($type === DocumentType::Receipt->value) {
            $subject = $document->subject !== null && trim($document->subject) !== ''
                ? trim($document->subject)
                : null;

            $receipt = [
                'received_from' => $document->client?->name,
                'purpose' => $subject,
                'purpose_lines' => $subject !== null ? [$subject] : [],
                'detail_lines' => [],
                'method' => null,
                'invoice_number' => null,
                'note' => $document->notes,
                'amount' => $totals->total,
                'issued_on' => $document->issued_on?->toDateString(),
            ];
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'captured_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'type' => $type,
            'title' => DocumentLabels::titleFor($type),
            'watermark' => $watermark,
            'document' => [
                'id' => (int) $document->id,
                'type' => $type,
                'number' => $numberValue,
                'client_id' => (int) $document->client_id,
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
                'tax_percent' => $taxPercent,
                'total' => $totals->total,
                'status' => $statusValue,
                'client' => [
                    'name' => $document->client?->name,
                    'address' => $document->client?->address,
                ],
                'contact' => [
                    'name' => $document->contact?->name,
                    'phone' => $document->contact?->phone,
                ],
            ],
            'items' => $items,
            'totals' => [
                'subtotal' => $totals->subtotal,
                'discount' => $totals->discount,
                'tax_percent' => $taxPercent,
                'tax' => $totals->tax,
                'total' => $totals->total,
                'terbilang' => $this->terbilang->toRupiah($totals->total),
            ],
            'profile' => [
                'name' => $profile->name,
                'address' => $profile->address,
                'phone' => $profile->phone,
                'email' => $profile->email,
                'bank_account' => $profile->bank_account,
                'default_payment_terms' => $profile->default_payment_terms,
                'default_warranty' => $profile->default_warranty,
                'default_notes' => $profile->default_notes,
                'logo_path' => $profile->logo_path,
                'stamp_path' => $profile->stamp_path,
                'signature_path' => $profile->signature_path,
            ],
            'payments' => $payments,
            'payment_summary' => [
                'net' => $net,
                'remaining' => $remaining,
            ],
            'receipt' => $receipt,
        ];
    }

    /**
     * @return list<array{type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>
     */
    public function rawItems(int $documentId): array
    {
        return DB::table('document_items')
            ->where('document_id', $documentId)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn ($row): array => [
                'type' => (string) $row->type,
                'description' => (string) $row->description,
                'qty' => $this->normalizeQty((string) $row->qty),
                'unit' => $row->unit !== null ? (string) $row->unit : null,
                'unit_price' => (int) $row->unit_price,
                'position' => (int) $row->position,
            ])
            ->all();
    }

    public function normalizeQty(string $qty): string
    {
        return $this->normalizeDecimal($qty);
    }

    /**
     * @return list<array{paid_on: string|null, amount: int, method: string|null, kind: string, label: string, notes: string|null}>
     */
    private function invoicePayments(int $documentId, int $total): array
    {
        $rows = DB::table('payments as p')
            ->where('p.invoice_id', $documentId)
            ->whereNull('p.reversal_of_id')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('payments as rev')
                    ->whereColumn('rev.reversal_of_id', 'p.id');
            })
            ->orderBy('p.paid_on')
            ->orderBy('p.id')
            ->get();

        $payments = [];
        $cumulative = 0;

        foreach ($rows as $row) {
            $amount = (int) $row->amount;
            $kind = $cumulative === 0 && $amount < $total ? 'dp' : 'pelunasan';

            $payments[] = [
                'paid_on' => $row->paid_on !== null ? (string) $row->paid_on : null,
                'amount' => $amount,
                'method' => $row->method !== null ? (string) $row->method : null,
                'kind' => $kind,
                'label' => $kind === 'dp' ? 'DP' : 'Pelunasan',
                'notes' => $row->notes !== null ? (string) $row->notes : null,
            ];

            $cumulative += $amount;
        }

        return $payments;
    }

    private function normalizeDecimal(mixed $value): string
    {
        $text = trim((string) $value);

        if ($text === '') {
            return '0';
        }

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        $text = ltrim($text, '0');

        if ($text === '' || $text[0] === '.') {
            $text = '0'.$text;
        }

        return $text;
    }
}

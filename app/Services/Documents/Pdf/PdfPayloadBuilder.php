<?php

namespace App\Services\Documents\Pdf;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\DocumentLabels;
use App\Services\Documents\Money;
use App\Services\Documents\Terbilang;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Mengubah payload snapshot beku menjadi view model siap cetak.
 * Semua pemformatan uang, tanggal (WIB), dan terbilang dilakukan di sini
 * sehingga renderer PDF tidak perlu mengakses database maupun jam sistem.
 */
final class PdfPayloadBuilder
{
    public function __construct(
        private readonly DocumentDates $dates = new DocumentDates,
        private readonly Terbilang $terbilang = new Terbilang,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function build(array $snapshot): array
    {
        $type = (string) ($snapshot['type'] ?? ($snapshot['document']['type'] ?? DocumentType::Invoice->value));

        if (! in_array($type, DocumentType::values(), true)) {
            throw new InvalidArgumentException("Jenis dokumen tidak dikenal: {$type}.");
        }

        $document = $this->arrayValue($snapshot, 'document');
        $profile = $this->arrayValue($snapshot, 'profile');
        $rawItems = $this->arrayValue($snapshot, 'items');
        $rawTotals = $this->arrayValue($snapshot, 'totals');
        $rawPayments = $this->arrayValue($snapshot, 'payments');
        $paymentSummary = $this->arrayValue($snapshot, 'payment_summary');
        $receipt = $this->arrayValue($snapshot, 'receipt');

        $items = $this->items($rawItems);
        $totals = $this->totals($rawTotals, $document, $items);
        $payments = $this->payments($rawPayments);
        $net = $this->intValue($paymentSummary, 'net', $this->sumPayments($payments));
        $remaining = $this->intValue($paymentSummary, 'remaining', max(0, $totals['total'] - $net));

        $status = (string) ($document['status'] ?? DocumentStatus::Draft->value);
        $watermark = $snapshot['watermark'] ?? null;
        $watermark = is_string($watermark) && trim($watermark) !== ''
            ? trim($watermark)
            : ($status === DocumentStatus::Draft->value ? DocumentLabels::DRAFT_WATERMARK : null);

        $client = $this->arrayValue($document, 'client');
        $contact = $this->arrayValue($document, 'contact');
        $clientName = $this->stringOrNull($client['name'] ?? null);
        $contactName = $this->stringOrNull($contact['name'] ?? null);
        $contactPhone = $this->stringOrNull($contact['phone'] ?? null);

        $formattedProfile = $this->profile($profile);
        $bank = $this->bankAccount($profile['bank_account'] ?? null);

        $terms = $this->firstFilled(
            $document['payment_terms'] ?? null,
            $profile['default_payment_terms'] ?? null,
        );
        $warranty = $this->firstFilled(
            $document['warranty'] ?? null,
            $profile['default_warranty'] ?? null,
        );
        $notes = $this->firstFilled(
            $document['notes'] ?? null,
            $profile['default_notes'] ?? null,
        );

        $issuedOn = $this->formatDate($document['issued_on'] ?? null);
        $issuedOnShort = $this->formatDate($document['issued_on'] ?? null, true);

        $view = [
            'type' => $type,
            'title' => DocumentLabels::titleFor($type),
            'watermark' => $watermark,
            'paid' => $status === DocumentStatus::Lunas->value,
            'place' => (string) config('documents.place', 'Jakarta'),
            'document' => [
                'number' => $this->stringOrNull($document['number'] ?? null),
                'subject' => $this->stringOrNull($document['subject'] ?? null),
                'job_location' => $this->stringOrNull($document['job_location'] ?? null),
                'status' => $status,
                'issued_on' => $issuedOn,
                'issued_on_short' => $issuedOnShort,
                'due_on' => $this->formatDate($document['due_on'] ?? null),
                'valid_until' => $this->formatDate($document['valid_until'] ?? null),
                'work_completed_on' => $this->formatDate($document['work_completed_on'] ?? null),
                'estimated_days' => $this->stringOrNull(
                    isset($document['estimated_days']) ? (string) $document['estimated_days'] : null
                ),
                'payment_terms' => $terms,
                'warranty' => $warranty,
                'notes' => $notes,
                'client' => [
                    'name' => $clientName,
                    'address' => $this->stringOrNull($client['address'] ?? null),
                ],
                'contact' => $contactName !== null || $contactPhone !== null
                    ? ['name' => $contactName, 'phone' => $contactPhone]
                    : null,
            ],
            'profile' => $formattedProfile,
            'bank' => $bank,
            'items' => $items,
            'totals' => [
                'subtotal' => $totals['subtotal'],
                'subtotal_text' => $this->money($totals['subtotal']),
                'discount' => $totals['discount'],
                'discount_text' => '- '.$this->money($totals['discount']),
                'tax_percent' => $totals['tax_percent'],
                'tax' => $totals['tax'],
                'tax_text' => $this->money($totals['tax']),
                'total' => $totals['total'],
                'total_text' => $this->money($totals['total']),
                'terbilang' => $totals['terbilang'],
            ],
            'payments' => $payments,
            'payment_summary' => [
                'net' => $net,
                'net_text' => $this->money($net),
                'remaining' => $remaining,
                'remaining_text' => $this->money($remaining),
            ],
            'receipt' => $this->receipt($receipt, $document, $items, $profile, $totals, $clientName, $payments, $issuedOn),
        ];

        return $view;
    }

    /**
     * @param  array<int, mixed>  $rawItems
     * @return list<array<string, mixed>>
     */
    private function items(array $rawItems): array
    {
        $normalized = [];
        $index = 0;

        foreach ($rawItems as $rawItem) {
            if (! is_array($rawItem)) {
                continue;
            }

            $index++;
            $qty = $rawItem['qty'] ?? '1';
            $qtyText = is_int($qty) || is_string($qty)
                ? $this->formatQty((string) $qty)
                : $this->formatQty((string) $qty);
            $unit = $this->stringOrNull($rawItem['unit'] ?? null);
            $unitPrice = $this->intValue($rawItem, 'unit_price', 0);
            $amount = $rawItem['amount'] ?? null;

            if (! is_int($amount)) {
                $amount = $this->lineAmount($qty, $unitPrice);
            }

            $description = (string) ($rawItem['description'] ?? '');
            $qtyLabel = trim($qtyText.' '.($unit ?? ''));

            $normalized[] = [
                'position' => is_int($rawItem['position'] ?? null) ? $rawItem['position'] : $index,
                'order' => $index,
                'description' => $description,
                'quote_description' => $this->quoteDescription($description, $qtyLabel),
                'qty' => $qtyText,
                'unit' => $unit,
                'qty_text' => $qtyLabel,
                'unit_price' => $unitPrice,
                'unit_price_text' => $this->money($unitPrice),
                'amount' => $amount,
                'amount_text' => $this->money($amount),
            ];
        }

        usort($normalized, static function (array $a, array $b): int {
            return [$a['position'], $a['order']] <=> [$b['position'], $b['order']];
        });

        $result = [];
        foreach ($normalized as $i => $row) {
            unset($row['position'], $row['order']);
            $row['number'] = $i + 1;
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $rawTotals
     * @param  array<string, mixed>  $document
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: int, discount: int, tax_percent: string, tax: int, total: int, terbilang: string}
     */
    private function totals(array $rawTotals, array $document, array $items): array
    {
        $lineSum = 0;
        foreach ($items as $item) {
            $lineSum = Money::add($lineSum, (int) $item['amount']);
        }

        $subtotal = $this->intValue($rawTotals, 'subtotal', $lineSum);
        $discount = $this->intValue($rawTotals, 'discount', $this->intValue($document, 'discount', 0));
        $taxPercent = (string) ($rawTotals['tax_percent'] ?? $document['tax_percent'] ?? '0');
        $tax = $this->intValue($rawTotals, 'tax', 0);
        $total = $this->intValue(
            $rawTotals,
            'total',
            max(0, $subtotal - $discount + $tax),
        );

        $terbilang = $this->stringOrNull($rawTotals['terbilang'] ?? null)
            ?? $this->terbilang->toRupiah($total);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax_percent' => $taxPercent,
            'tax' => $tax,
            'total' => $total,
            'terbilang' => $terbilang,
        ];
    }

    /**
     * @param  array<int, mixed>  $rawPayments
     * @return list<array<string, mixed>>
     */
    private function payments(array $rawPayments): array
    {
        $payments = [];

        foreach ($rawPayments as $rawPayment) {
            if (! is_array($rawPayment)) {
                continue;
            }

            $amount = $this->intValue($rawPayment, 'amount', 0);

            if ($amount <= 0) {
                continue;
            }

            $label = $this->stringOrNull($rawPayment['label'] ?? null);
            if ($label === null) {
                $kind = strtolower((string) ($rawPayment['kind'] ?? ''));
                $label = match ($kind) {
                    'dp', 'uang_muka' => 'DP',
                    'pelunasan' => 'Pelunasan',
                    default => 'Pembayaran',
                };
            }

            $method = $this->stringOrNull($rawPayment['method'] ?? null);

            $payments[] = [
                'label' => $label,
                'paid_on' => $this->formatDate($rawPayment['paid_on'] ?? null, true),
                'amount' => $amount,
                'amount_text' => '- '.$this->money($amount),
                'method' => $method,
                'method_text' => $this->methodLabel($method),
                'notes' => $this->stringOrNull($rawPayment['notes'] ?? null),
            ];
        }

        return $payments;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    private function profile(array $profile): array
    {
        return [
            'name' => $this->stringOrNull($profile['name'] ?? null) ?? '',
            'address' => $this->stringOrNull($profile['address'] ?? null),
            'phone' => $this->stringOrNull($profile['phone'] ?? null),
            'email' => $this->stringOrNull($profile['email'] ?? null),
            'logo_path' => $this->stringOrNull($profile['logo_path'] ?? null),
            'stamp_path' => $this->stringOrNull($profile['stamp_path'] ?? null),
            'signature_path' => $this->stringOrNull($profile['signature_path'] ?? null),
            'default_payment_terms' => $this->stringOrNull($profile['default_payment_terms'] ?? null),
            'default_warranty' => $this->stringOrNull($profile['default_warranty'] ?? null),
            'default_notes' => $this->stringOrNull($profile['default_notes'] ?? null),
        ];
    }

    /**
     * Teks rekening multi-baris: nama bank, nomor rekening, atas nama.
     *
     * @return array{bank: ?string, number: ?string, account_name: ?string}
     */
    private function bankAccount(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return ['bank' => null, 'number' => null, 'account_name' => null];
        }

        $lines = preg_split('/\R/u', trim($raw)) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));

        return [
            'bank' => $lines[0] ?? null,
            'number' => $lines[1] ?? null,
            'account_name' => $lines[2] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $receipt
     * @param  array<string, mixed>  $document
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $profile
     * @param  array{subtotal: int, discount: int, tax_percent: string, tax: int, total: int, terbilang: string}  $totals
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>
     */
    private function receipt(
        array $receipt,
        array $document,
        array $items,
        array $profile,
        array $totals,
        ?string $clientName,
        array $payments,
        ?string $issuedOn,
    ): array {
        $amount = $this->intValue($receipt, 'amount', $totals['total']);

        $purposeLines = [];
        if (isset($receipt['purpose_lines']) && is_array($receipt['purpose_lines'])) {
            foreach ($receipt['purpose_lines'] as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $purposeLines[] = trim($line);
                }
            }
        }

        if ($purposeLines === []) {
            $purpose = $this->stringOrNull($receipt['purpose'] ?? null) ?? $this->stringOrNull($document['subject'] ?? null);

            if ($purpose !== null) {
                $purposeLines[] = $purpose;
            } else {
                foreach ($items as $item) {
                    $description = trim((string) $item['description']);
                    if ($description !== '') {
                        $purposeLines[] = $description;
                    }
                }
            }
        }

        $detailLines = [];
        if (isset($receipt['detail_lines']) && is_array($receipt['detail_lines'])) {
            foreach ($receipt['detail_lines'] as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $detailLines[] = trim($line);
                }
            }
        }

        $invoiceNumber = $this->stringOrNull($receipt['invoice_number'] ?? null);
        $method = $this->stringOrNull($receipt['method'] ?? null);
        $note = $this->firstFilled(
            $receipt['note'] ?? null,
            $profile['default_notes'] ?? null,
        );

        return [
            'received_from' => $this->stringOrNull($receipt['received_from'] ?? null) ?? $clientName,
            'purpose_lines' => $purposeLines,
            'detail_lines' => $detailLines,
            'method' => $method,
            'method_text' => $this->methodLabel($method),
            'invoice_number' => $invoiceNumber,
            'note' => $note,
            'amount' => $amount,
            'amount_text' => $this->money($amount),
            'terbilang' => $this->terbilang->toRupiah($amount),
            'date_text' => $this->formatDate($receipt['issued_on'] ?? ($document['issued_on'] ?? null)),
            'stamp_note' => $this->stringOrNull($receipt['stamp_note'] ?? null) ?? DocumentLabels::receiptStampNote(),
            'payments' => $payments,
        ];
    }

    private function quoteDescription(string $description, string $qtyLabel): string
    {
        if ($qtyLabel === '' || $qtyLabel === '1') {
            return $description;
        }

        return $description.' ('.$qtyLabel.')';
    }

    private function lineAmount(mixed $qty, int $unitPrice): int
    {
        if ($unitPrice === 0) {
            return 0;
        }

        $qtyString = is_int($qty) || is_string($qty) ? (string) $qty : '1';
        $scaled = Money::parseScaled($qtyString, 3);

        if ($scaled <= 0) {
            return 0;
        }

        if ($scaled > intdiv(PHP_INT_MAX, $unitPrice)) {
            throw new InvalidArgumentException('Nominal baris melebihi batas aman.');
        }

        return Money::roundHalfUpScaled($scaled * $unitPrice, 3);
    }

    private function formatQty(string $qty): string
    {
        $qty = trim($qty);

        if ($qty === '') {
            return '1';
        }

        if (str_contains($qty, '.')) {
            $qty = rtrim(rtrim($qty, '0'), '.');
        }

        return str_replace('.', ',', $qty);
    }

    private function formatDate(mixed $value, bool $short = false): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            $date = CarbonImmutable::instance($value)->setTimezone(DocumentDates::TIMEZONE);
        } elseif (is_string($value) && trim($value) !== '') {
            try {
                $date = CarbonImmutable::parse($value, DocumentDates::TIMEZONE);
            } catch (\Throwable) {
                return null;
            }
        } else {
            return null;
        }

        return $short ? $this->dates->formatTanggalTabel($date) : $this->dates->formatTanggal($date);
    }

    private function money(int $amount): string
    {
        $sign = $amount < 0 ? '- ' : '';

        return $sign.'Rp '.number_format(abs($amount), 0, ',', '.');
    }

    private function methodLabel(?string $method): ?string
    {
        if ($method === null) {
            return null;
        }

        return match (strtolower($method)) {
            'tunai', 'cash' => 'Tunai',
            'transfer', 'bank' => 'Transfer',
            'lainnya', 'other' => 'Lainnya',
            default => ucfirst($method),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     */
    private function sumPayments(array $payments): int
    {
        $sum = 0;

        foreach ($payments as $payment) {
            $sum = Money::add($sum, (int) $payment['amount']);
        }

        return $sum;
    }

    private function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $text = $this->stringOrNull($value);

            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function arrayValue(array $source, string $key): array
    {
        $value = $source[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function intValue(array $source, string $key, int $default): int
    {
        $value = $source[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }

        return $default;
    }
}

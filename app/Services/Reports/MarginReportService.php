<?php

namespace App\Services\Reports;

use App\Models\Document;
use App\Services\Documents\DocumentCalculator;
use App\Services\Documents\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MarginReportService
{
    public function __construct(
        private readonly DocumentCalculator $calculator,
    ) {}

    public function forDocument(int $documentId): DocumentMargin
    {
        /** @var Document $document */
        $document = Document::query()->findOrFail($documentId);

        $itemRows = DB::table('document_items')
            ->where('document_id', $documentId)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'type', 'description', 'qty', 'unit_price', 'position']);

        $lines = [];

        foreach ($itemRows as $row) {
            $lines[] = [
                'qty' => $this->normalizeQty((string) $row->qty),
                'unit_price' => (int) $row->unit_price,
            ];
        }

        $discount = (int) $document->discount;

        if ($lines === []) {
            $subtotal = (int) $document->total;
            $discount = 0;
            $lineAmounts = [];
        } else {
            $totals = $this->calculator->calculate($lines, $discount, '0');
            $subtotal = $totals->subtotal;
            $discount = $totals->discount;
            $lineAmounts = array_map(static fn (array $line): int => $line['amount'], $totals->lines);
        }

        $itemIds = $itemRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $costs = [];
        $counts = [];

        if ($itemIds !== []) {
            $aggregates = DB::table('expenses')
                ->whereIn('document_item_id', $itemIds)
                ->whereNull('deleted_at')
                ->groupBy('document_item_id')
                ->selectRaw('document_item_id, SUM(amount) AS total, COUNT(*) AS total_rows')
                ->get();

            foreach ($aggregates as $aggregate) {
                $itemId = (int) $aggregate->document_item_id;
                $costs[$itemId] = (int) $aggregate->total;
                $counts[$itemId] = (int) $aggregate->total_rows;
            }
        }

        $items = [];
        $totalModal = 0;

        foreach ($itemRows as $index => $row) {
            $itemId = (int) $row->id;
            $revenue = (int) ($lineAmounts[$index] ?? 0);
            $cost = $costs[$itemId] ?? 0;
            $count = $counts[$itemId] ?? 0;
            $margin = Money::sub($revenue, $cost);
            $totalModal = Money::add($totalModal, $cost);

            $items[] = new ItemMargin(
                position: (int) $row->position,
                description: (string) $row->description,
                type: (string) $row->type,
                qty: $this->normalizeQty((string) $row->qty),
                unitPrice: (int) $row->unit_price,
                revenue: $revenue,
                cost: $cost,
                margin: $margin,
                marginPercent: $this->percent($margin, $revenue),
                hasCost: $count > 0,
            );
        }

        $dasar = Money::sub($subtotal, $discount);
        $labaKotor = Money::sub($dasar, $totalModal);

        return new DocumentMargin(
            documentId: (int) $document->id,
            items: $items,
            subtotal: $subtotal,
            discount: $discount,
            totalModal: $totalModal,
            dasar: $dasar,
            labaKotor: $labaKotor,
            persen: $this->percent($labaKotor, $dasar),
        );
    }

    /**
     * @return array{documents: list<array<string, mixed>>, totals: array{total_modal: int, dasar: int, laba_kotor: int, persen: string|null}}
     */
    public function forPeriod(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $documents = Document::query()
            ->whereIn('type', ['invoice', 'quote'])
            ->whereNotIn('status', ['Draft', 'Dibatalkan', 'Ditolak', 'Kedaluwarsa'])
            ->whereBetween('issued_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('issued_on')
            ->orderBy('id')
            ->get(['id', 'number', 'type', 'status', 'issued_on', 'client_id']);

        $clientIds = $documents->pluck('client_id')->filter()->unique()->values()->all();
        $clientNames = $clientIds === []
            ? []
            : DB::table('clients')->whereIn('id', $clientIds)->pluck('name', 'id')->all();

        $groups = [];
        $totalModal = 0;
        $totalDasar = 0;
        $totalLaba = 0;

        foreach ($documents as $document) {
            $margin = $this->forDocument((int) $document->id);

            $groups[] = [
                'document_id' => $margin->documentId,
                'number' => $document->number,
                'type' => $document->type?->value ?? (string) $document->type,
                'status' => $document->status?->value ?? (string) $document->status,
                'issued_on' => $document->issued_on?->toDateString(),
                'client_name' => $clientNames[(int) $document->client_id] ?? null,
                'items' => array_map(static fn (ItemMargin $item): array => $item->toArray(), $margin->items),
                'subtotal' => $margin->subtotal,
                'discount' => $margin->discount,
                'total_modal' => $margin->totalModal,
                'dasar' => $margin->dasar,
                'laba_kotor' => $margin->labaKotor,
                'persen' => $margin->persen,
            ];

            $totalModal = Money::add($totalModal, $margin->totalModal);
            $totalDasar = Money::add($totalDasar, $margin->dasar);
            $totalLaba = Money::add($totalLaba, $margin->labaKotor);
        }

        return [
            'documents' => $groups,
            'totals' => [
                'total_modal' => $totalModal,
                'dasar' => $totalDasar,
                'laba_kotor' => $totalLaba,
                'persen' => $this->percent($totalLaba, $totalDasar),
            ],
        ];
    }

    /**
     * Persentase 1 desimal half-up, tanpa float. Null bila penyebut nol.
     */
    private function percent(int $numerator, int $denominator): ?string
    {
        if ($denominator === 0) {
            return null;
        }

        $scaled = Money::roundHalfUp($numerator * 1000, $denominator);
        $sign = $scaled < 0 ? '-' : '';
        $absolute = abs($scaled);

        return $sign.intdiv($absolute, 10).'.'.($absolute % 10);
    }

    private function normalizeQty(string $qty): string
    {
        $text = trim($qty);

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '0' : $text;
    }
}

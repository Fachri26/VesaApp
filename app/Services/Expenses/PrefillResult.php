<?php

namespace App\Services\Expenses;

/**
 * Hasil prefill form dokumen dari pengeluaran yang belum ditagihkan.
 * Sengaja tidak membawa nominal beli pengeluaran.
 */
final class PrefillResult
{
    /**
     * @param  list<array{type: string, description: string, qty: string, unit: string, unit_price: string, expense_ids: list<int>}>  $items
     */
    public function __construct(
        public readonly int $clientId,
        public readonly ?int $scheduleId,
        public readonly array $items,
    ) {}

    /**
     * @return list<int>
     */
    public function expenseIds(): array
    {
        $ids = [];

        foreach ($this->items as $item) {
            foreach ($item['expense_ids'] as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array{client_id: int, schedule_id: int|null, items: list<array{type: string, description: string, qty: string, unit: string, unit_price: string, expense_ids: list<int>}>}
     */
    public function toFormProps(): array
    {
        return [
            'client_id' => $this->clientId,
            'schedule_id' => $this->scheduleId,
            'items' => $this->items,
        ];
    }
}

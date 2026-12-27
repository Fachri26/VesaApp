<?php

namespace App\Services\Reports;

final class CashReport
{
    /**
     * @param  list<array{day: int, date: string, income: int, expense: int}>  $daily
     * @param  list<array{name: string, total: int, percentage: string}>  $categories
     * @param  list<array{key: string, label: string, amount: int}>  $incomeSources
     * @param  array{expense_waiting: int, conflict_cases: int, failed_messages: int, total: int}  $pending
     */
    public function __construct(
        public readonly int $year,
        public readonly int $month,
        public readonly string $label,
        public readonly int $income,
        public readonly int $expense,
        public readonly int $net,
        public readonly int $paymentCount,
        public readonly int $expenseCount,
        public readonly array $daily,
        public readonly array $categories,
        public readonly array $incomeSources,
        public readonly array $pending,
    ) {}

    /**
     * DTO untuk Inertia: semua nominal dikirim sebagai string digit.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'year' => $this->year,
            'month' => $this->month,
            'label' => $this->label,
            'bulan' => sprintf('%04d-%02d', $this->year, $this->month),
            'income' => (string) $this->income,
            'expense' => (string) $this->expense,
            'net' => (string) $this->net,
            'payment_count' => $this->paymentCount,
            'expense_count' => $this->expenseCount,
            'daily' => array_map(static fn (array $day): array => [
                'day' => $day['day'],
                'date' => $day['date'],
                'income' => (string) $day['income'],
                'expense' => (string) $day['expense'],
            ], $this->daily),
            'categories' => array_map(static fn (array $category): array => [
                'name' => $category['name'],
                'total' => (string) $category['total'],
                'percentage' => $category['percentage'],
            ], $this->categories),
            'income_sources' => array_map(static fn (array $source): array => [
                'key' => $source['key'],
                'label' => $source['label'],
                'amount' => (string) $source['amount'],
            ], $this->incomeSources),
            'pending' => $this->pending,
        ];
    }
}

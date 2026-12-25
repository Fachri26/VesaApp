<?php

namespace Database\Factories;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    protected $model = Expense::class;

    public function definition(): array
    {
        $spentOn = now('Asia/Jakarta')->toDateString();

        return [
            'category_id' => ExpenseCategory::factory(),
            'client_id' => null,
            'schedule_id' => null,
            'document_item_id' => null,
            'amount' => fake()->numberBetween(10_000, 500_000),
            'spent_on' => $spentOn,
            'item_name' => fake()->words(2, true),
            'supplier' => fake()->company(),
            'notes' => null,
            'paid_on' => $spentOn,
            'status' => ExpenseStatus::SudahDibayar->value,
            'version' => 1,
        ];
    }

    public function belumDibayar(): static
    {
        return $this->state(fn (): array => [
            'status' => ExpenseStatus::BelumDibayar->value,
            'paid_on' => null,
        ]);
    }
}

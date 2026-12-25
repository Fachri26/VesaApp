<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\Document;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'invoice_id' => null,
            'reversal_of_id' => null,
            'paid_on' => '2026-12-25',
            'amount' => 100000,
            'method' => PaymentMethod::Tunai->value,
            'category' => 'penjualan_langsung',
            'notes' => null,
            'is_overpayment' => false,
        ];
    }

    public function forInvoice(Document $invoice): static
    {
        return $this->state(fn (): array => [
            'invoice_id' => $invoice->id,
            'category' => null,
        ]);
    }
}

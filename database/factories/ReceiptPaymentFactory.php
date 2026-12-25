<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\Payment;
use App\Models\ReceiptPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReceiptPayment>
 */
class ReceiptPaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'receipt_id' => Document::factory()->receipt(),
            'payment_id' => Payment::factory(),
        ];
    }
}

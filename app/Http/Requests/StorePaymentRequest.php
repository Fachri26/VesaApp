<?php

namespace App\Http\Requests;

use App\Models\Payment;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Payment::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $method = $this->input('method');

        if (is_string($method)) {
            $this->merge(['method' => trim($method)]);
        }

        $notes = $this->input('notes');

        if (is_string($notes) && trim($notes) === '') {
            $this->merge(['notes' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'paid_on' => [
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    try {
                        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, DocumentDates::TIMEZONE);
                    } catch (\Throwable) {
                        $fail('Tanggal pembayaran tidak valid.');

                        return;
                    }

                    if ($date === false || $date->format('Y-m-d') !== $value) {
                        $fail('Tanggal pembayaran tidak valid.');

                        return;
                    }

                    if ($date->greaterThan(CarbonImmutable::now(DocumentDates::TIMEZONE)->startOfDay())) {
                        $fail('Tanggal pembayaran tidak boleh setelah hari ini (WIB).');
                    }
                },
            ],
            'amount' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_int($value)) {
                        $digits = (string) $value;
                    } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
                        $digits = trim($value);
                    } else {
                        $fail('Nominal harus berupa angka bulat rupiah tanpa desimal.');

                        return;
                    }

                    $amount = (int) $digits;

                    if ($amount < 1) {
                        $fail('Nominal pembayaran harus lebih dari 0.');

                        return;
                    }

                    if ($amount > Money::MAX_SAFE) {
                        $fail('Nominal pembayaran melebihi batas aman.');
                    }
                },
            ],
            'method' => ['required', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:500'],
            'as_overpayment' => ['sometimes', 'boolean'],
            'confirm_similar' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'paid_on.required' => 'Tanggal pembayaran wajib diisi.',
            'paid_on.date_format' => 'Tanggal pembayaran harus berformat YYYY-MM-DD.',
            'amount.required' => 'Nominal pembayaran wajib diisi.',
            'method.required' => 'Metode pembayaran wajib diisi.',
            'method.string' => 'Metode pembayaran tidak valid.',
            'method.max' => 'Metode pembayaran maksimal 50 karakter.',
            'notes.string' => 'Catatan pembayaran tidak valid.',
            'notes.max' => 'Catatan pembayaran maksimal 500 karakter.',
            'as_overpayment.boolean' => 'Penanda kelebihan bayar tidak valid.',
            'confirm_similar.boolean' => 'Penanda konfirmasi pembayaran mirip tidak valid.',
        ];
    }
}

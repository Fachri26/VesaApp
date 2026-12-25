<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Models\Document;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\Money;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Document::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $issuedOn = $this->input('issued_on');

        if (! is_string($issuedOn) || trim($issuedOn) === '') {
            $this->merge([
                'issued_on' => app(DocumentDates::class)->issuedOn()->toDateString(),
            ]);
        }

        if ($this->isFromPayments()) {
            $invoiceId = $this->input('invoice_id');

            if (is_numeric($invoiceId)) {
                $this->merge(['invoice_id' => (int) $invoiceId]);
            }

            return;
        }

        $subject = $this->input('subject');
        $purpose = $this->input('purpose');

        if ((! is_string($subject) || trim($subject) === '') && is_string($purpose) && trim($purpose) !== '') {
            $this->merge(['subject' => trim($purpose)]);
        }
    }

    public function isFromPayments(): bool
    {
        return $this->routeIs('receipts.from-payments') || $this->has('payment_ids');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isFromPayments()) {
            return [
                'invoice_id' => [
                    'nullable',
                    'integer',
                    'min:1',
                    Rule::exists('documents', 'id')->where('type', DocumentType::Invoice->value),
                ],
                'payment_ids' => ['required', 'array', 'min:1', 'max:100'],
                'payment_ids.*' => ['required', 'integer', 'distinct', 'min:1', Rule::exists('payments', 'id')],
                'issued_on' => ['required', 'date_format:Y-m-d'],
                'subject' => ['nullable', 'string', 'max:2000'],
                'purpose' => ['nullable', 'string', 'max:2000'],
                'notes' => ['nullable', 'string', 'max:5000'],
            ];
        }

        return $this->directRules();
    }

    /**
     * @return array<string, mixed>
     */
    protected function directRules(): array
    {
        $maxAmount = Money::MAX_SAFE;
        $hasItems = is_array($this->input('items')) && count($this->input('items')) > 0;

        return [
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'payer_name' => ['required', 'string', 'max:2000'],
            'client_id' => ['nullable', 'integer', 'min:1', Rule::exists('clients', 'id')],
            'category' => ['required', Rule::in(['penjualan_langsung', 'servis_langsung'])],
            'method' => ['required', 'string', 'max:50'],
            'subject' => ['required', 'string', 'max:2000'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'amount' => [
                Rule::requiredIf(! $hasItems),
                'nullable',
                'integer',
                'min:1',
                'max:'.$maxAmount,
            ],
            'discount' => ['nullable', 'integer', 'min:0', 'max:'.$maxAmount],
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.type' => ['required', Rule::in(ItemType::values())],
            'items.*.description' => ['required', 'string', 'max:2000'],
            'items.*.qty' => ['required', $this->qtyRule()],
            'items.*.unit' => ['nullable', 'string', 'max:100'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:'.$maxAmount],
            'items.*.position' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return Closure(string, mixed, Closure(string): void): void
     */
    protected function qtyRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_float($value) || is_bool($value) || is_array($value) || $value === null) {
                $fail('Jumlah harus berupa angka lebih dari 0 dengan maksimal 3 angka desimal.');

                return;
            }

            $text = trim((string) $value);

            if (preg_match('/^\d+(?:\.\d{1,3})?$/', $text) !== 1) {
                $fail('Jumlah harus berupa angka lebih dari 0 dengan maksimal 3 angka desimal.');

                return;
            }

            try {
                if (Money::parseScaled($text, 3) <= 0) {
                    $fail('Jumlah harus lebih besar dari 0.');
                }
            } catch (\Throwable) {
                $fail('Jumlah harus berupa angka lebih dari 0 dengan maksimal 3 angka desimal.');
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_ids.required' => 'Pilih minimal satu pembayaran.',
            'payment_ids.array' => 'Pilihan pembayaran tidak valid.',
            'payment_ids.min' => 'Pilih minimal satu pembayaran.',
            'payment_ids.*.exists' => 'Pembayaran tidak ditemukan.',
            'payment_ids.*.distinct' => 'Pembayaran tidak boleh dipilih dua kali.',
            'invoice_id.exists' => 'Invoice tidak ditemukan.',
            'issued_on.required' => 'Tanggal dokumen wajib diisi.',
            'issued_on.date_format' => 'Tanggal dokumen harus berformat YYYY-MM-DD.',
            'payer_name.required' => 'Nama pemberi wajib diisi.',
            'payer_name.max' => 'Nama pemberi maksimal 2000 karakter.',
            'client_id.exists' => 'Klien tidak ditemukan.',
            'category.required' => 'Kategori kwitansi wajib dipilih.',
            'category.in' => 'Kategori kwitansi tidak dikenal.',
            'method.required' => 'Metode pembayaran wajib diisi.',
            'method.max' => 'Metode pembayaran maksimal 50 karakter.',
            'subject.required' => 'Keperluan pembayaran wajib diisi.',
            'subject.max' => 'Keperluan pembayaran maksimal 2000 karakter.',
            'amount.required' => 'Nominal kwitansi wajib diisi bila item kosong.',
            'amount.integer' => 'Nominal kwitansi harus berupa angka bulat rupiah.',
            'amount.min' => 'Nominal kwitansi harus lebih dari 0.',
            'amount.max' => 'Nominal kwitansi melebihi batas aman.',
            'discount.integer' => 'Diskon harus berupa rupiah bulat.',
            'discount.min' => 'Diskon tidak boleh negatif.',
            'items.array' => 'Item tidak valid.',
            'items.max' => 'Jumlah item maksimal 200 baris.',
            'items.*.type.required' => 'Tipe item wajib dipilih.',
            'items.*.type.in' => 'Tipe item tidak dikenal.',
            'items.*.description.required' => 'Uraian item wajib diisi.',
            'items.*.qty.required' => 'Jumlah item wajib diisi.',
            'items.*.unit_price.required' => 'Harga satuan wajib diisi.',
            'items.*.unit_price.integer' => 'Harga satuan harus berupa rupiah bulat.',
            'items.*.unit_price.min' => 'Harga satuan tidak boleh negatif.',
        ];
    }
}

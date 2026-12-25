<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Enums\ItemType;
use App\Models\Client;
use App\Models\Document;
use App\Models\Schedule;
use App\Services\Documents\DocumentDates;
use App\Services\Documents\Money;
use App\Services\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Document::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $routeDocument = $this->route('document');

        if ($routeDocument instanceof Document) {
            // Jenis dokumen tidak dapat diubah lewat form; selalu ikuti dokumen tersimpan.
            $this->merge(['type' => $routeDocument->type?->value ?? (string) $routeDocument->type]);
        }

        $type = $this->input('type');

        if (! is_string($type) || $type === '') {
            $type = null;
        }

        $issuedOn = $this->input('issued_on');

        if (! is_string($issuedOn) || trim($issuedOn) === '') {
            $issuedOn = app(DocumentDates::class)->issuedOn()->toDateString();
            $this->merge(['issued_on' => $issuedOn]);
        }

        if (! $this->isDate($issuedOn)) {
            return;
        }

        $baseDate = CarbonImmutable::createFromFormat('!Y-m-d', $issuedOn, DocumentDates::TIMEZONE);

        if ($type === DocumentType::Invoice->value && $this->blank('due_on')) {
            $client = is_numeric($this->input('client_id'))
                ? Client::query()->find((int) $this->input('client_id'))
                : null;
            $days = $client?->default_due_days ?? (int) app(SettingsRepository::class)->get('invoice.due_days');
            $this->merge(['due_on' => $baseDate->addDays(max(0, $days))->toDateString()]);
        }

        if ($type === DocumentType::Quote->value && $this->blank('valid_until')) {
            $this->merge(['valid_until' => $baseDate->addDays(14)->toDateString()]);
        }

        if ($type === DocumentType::Invoice->value && $this->blank('work_completed_on') && is_numeric($this->input('schedule_id'))) {
            $schedule = Schedule::query()
                ->whereKey((int) $this->input('schedule_id'))
                ->whereNull('deleted_at')
                ->first();

            if ($schedule?->completed_on !== null) {
                $this->merge(['work_completed_on' => $schedule->completed_on->toDateString()]);
            }
        }
    }

    private function blank(string $key): bool
    {
        $value = $this->input($key);

        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'type' => ['required', Rule::in([DocumentType::Invoice->value, DocumentType::Quote->value])],
        ], $this->commonRules());
    }

    /**
     * @return array<string, mixed>
     */
    protected function commonRules(): array
    {
        $maxAmount = Money::MAX_SAFE;
        $isInvoice = fn (): bool => $this->input('type') === DocumentType::Invoice->value;
        $isQuote = fn (): bool => $this->input('type') === DocumentType::Quote->value;

        return [
            'client_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id')->whereNull('archived_at')->whereNull('merged_into_id'),
            ],
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')],
            'schedule_id' => ['nullable', 'integer', Rule::exists('schedules', 'id')->whereNull('deleted_at')],
            'subject' => ['nullable', 'string', 'max:2000'],
            'job_location' => ['nullable', 'string', 'max:2000'],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'due_on' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::requiredIf($isInvoice),
            ],
            'work_completed_on' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::requiredIf($isInvoice),
            ],
            'valid_until' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::requiredIf($isQuote),
            ],
            'estimated_days' => ['nullable', 'string', 'max:2000'],
            'payment_terms' => ['nullable', 'string', 'max:5000'],
            'warranty' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'discount' => ['nullable', 'integer', 'min:0', 'max:'.$maxAmount],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.type' => ['required', Rule::in(ItemType::values())],
            'items.*.description' => ['required', 'string', 'max:2000'],
            'items.*.qty' => ['required', $this->qtyRule()],
            'items.*.unit' => ['nullable', 'string', 'max:100'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:'.$maxAmount],
            'items.*.position' => ['nullable', 'integer', 'min:0'],
            'items.*.expense_ids' => ['nullable', 'array', 'max:200'],
            'items.*.expense_ids.*' => ['integer', 'min:1'],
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

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $clientId = $this->input('client_id');
            $contactId = $this->input('contact_id');
            $scheduleId = $this->input('schedule_id');

            if (is_numeric($clientId) && is_numeric($contactId)) {
                $attached = DB::table('client_contact')
                    ->where('client_id', (int) $clientId)
                    ->where('contact_id', (int) $contactId)
                    ->exists();

                if (! $attached) {
                    $validator->errors()->add('contact_id', 'Kontak harus terdaftar pada klien yang dipilih.');
                }
            }

            if ($scheduleId !== null && $scheduleId !== '' && is_numeric($clientId)) {
                $belongs = Schedule::query()
                    ->whereKey((int) $scheduleId)
                    ->where('client_id', (int) $clientId)
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add('schedule_id', 'Jadwal harus milik klien yang dipilih.');
                }
            }

            $issuedOn = $this->input('issued_on');
            $dueOn = $this->input('due_on');
            $validUntil = $this->input('valid_until');

            if ($this->isDate($issuedOn) && $this->isDate($dueOn) && $dueOn < $issuedOn) {
                $validator->errors()->add('due_on', 'Jatuh tempo tidak boleh sebelum tanggal invoice.');
            }

            if ($this->isDate($issuedOn) && $this->isDate($validUntil) && $validUntil < $issuedOn) {
                $validator->errors()->add('valid_until', 'Masa berlaku tidak boleh sebelum tanggal penawaran.');
            }

            $items = $this->input('items');

            if (is_array($items)) {
                $seenExpenseIds = [];

                foreach ($items as $item) {
                    if (! is_array($item) || ! isset($item['expense_ids']) || ! is_array($item['expense_ids'])) {
                        continue;
                    }

                    foreach ($item['expense_ids'] as $expenseId) {
                        if (! is_int($expenseId) && ! (is_string($expenseId) && ctype_digit($expenseId))) {
                            continue;
                        }

                        $normalizedId = (int) $expenseId;

                        if (isset($seenExpenseIds[$normalizedId])) {
                            $validator->errors()->add('items', 'Pengeluaran yang sama tidak dapat ditautkan ke lebih dari satu item.');

                            break 2;
                        }

                        $seenExpenseIds[$normalizedId] = true;
                    }
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.required' => 'Jenis dokumen wajib dipilih.',
            'type.in' => 'Jenis dokumen tidak dikenal.',
            'client_id.required' => 'Klien wajib dipilih.',
            'client_id.exists' => 'Klien tidak aktif atau tidak ditemukan.',
            'contact_id.required' => 'Kontak "Up." wajib dipilih.',
            'contact_id.exists' => 'Kontak tidak ditemukan.',
            'schedule_id.exists' => 'Jadwal tidak ditemukan.',
            'issued_on.required' => 'Tanggal dokumen wajib diisi.',
            'issued_on.date_format' => 'Tanggal dokumen harus berformat YYYY-MM-DD.',
            'due_on.required' => 'Jatuh tempo wajib diisi untuk invoice.',
            'due_on.date_format' => 'Jatuh tempo harus berformat YYYY-MM-DD.',
            'work_completed_on.required' => 'Tanggal pekerjaan selesai wajib diisi untuk invoice.',
            'work_completed_on.date_format' => 'Tanggal pekerjaan selesai harus berformat YYYY-MM-DD.',
            'valid_until.required' => 'Masa berlaku wajib diisi untuk penawaran.',
            'valid_until.date_format' => 'Masa berlaku harus berformat YYYY-MM-DD.',
            'discount.integer' => 'Diskon harus berupa rupiah bulat.',
            'discount.min' => 'Diskon tidak boleh negatif.',
            'items.required' => 'Tambahkan minimal satu item.',
            'items.array' => 'Item tidak valid.',
            'items.min' => 'Tambahkan minimal satu item.',
            'items.max' => 'Jumlah item maksimal 200 baris.',
            'items.*.type.required' => 'Tipe item wajib dipilih.',
            'items.*.type.in' => 'Tipe item tidak dikenal.',
            'items.*.description.required' => 'Uraian item wajib diisi.',
            'items.*.qty.required' => 'Jumlah item wajib diisi.',
            'items.*.unit_price.required' => 'Harga satuan wajib diisi.',
            'items.*.unit_price.integer' => 'Harga satuan harus berupa rupiah bulat.',
            'items.*.unit_price.min' => 'Harga satuan tidak boleh negatif.',
            'items.*.expense_ids.array' => 'Daftar pengeluaran tidak valid.',
            'items.*.expense_ids.*.integer' => 'Pengeluaran tidak valid.',
            'items.*.expense_ids.*.min' => 'Pengeluaran tidak valid.',
        ];
    }

    protected function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}

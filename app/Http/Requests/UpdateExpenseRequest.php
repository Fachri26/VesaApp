<?php

namespace App\Http\Requests;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expense = $this->route('expense');

        return $expense instanceof Expense && ($this->user()?->can('update', $expense) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')],
            'spent_on' => ['required', 'date_format:Y-m-d'],
            'item_name' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn (): bool => $this->isSparepartCategory())],
            'supplier' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['sudah_dibayar', 'belum_dibayar'])],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')],
            'schedule_id' => ['nullable', 'integer', Rule::exists('schedules', 'id')->whereNull('deleted_at')],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $expense = $this->route('expense');

            if ($expense instanceof Expense) {
                $category = ExpenseCategory::query()->find((int) $this->input('category_id'));

                if ($category !== null && ! $category->is_active && $category->id !== $expense->category_id) {
                    $validator->errors()->add('category_id', 'Kategori nonaktif tidak dapat dipilih.');
                }
            }

            $scheduleId = $this->input('schedule_id');
            $clientId = $this->input('client_id');

            if ($scheduleId !== null && $scheduleId !== '') {
                if ($clientId === null || $clientId === '') {
                    $validator->errors()->add('schedule_id', 'Pilih klien terlebih dahulu sebelum memilih jadwal.');

                    return;
                }

                $belongs = Schedule::query()
                    ->whereKey((int) $scheduleId)
                    ->where('client_id', (int) $clientId)
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add('schedule_id', 'Jadwal harus milik klien yang dipilih.');
                }
            }
        });
    }

    private function isSparepartCategory(): bool
    {
        $categoryId = $this->input('category_id');

        if ($categoryId === null || $categoryId === '') {
            return false;
        }

        $category = ExpenseCategory::query()->find((int) $categoryId);

        return $category !== null && strtolower($category->name) === 'sparepart';
    }
}

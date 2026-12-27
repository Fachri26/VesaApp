<?php

namespace App\Http\Requests;

use App\Policies\CashReportPolicy;
use App\Support\Wib;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CashReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        if ($this->routeIs('cash-report.export') || $this->routeIs('cash-report.export.csv') || $this->routeIs('cash-report.export.xlsx')) {
            return Gate::forUser($user)->allows('export', CashReportPolicy::class);
        }

        return Gate::forUser($user)->allows('view', CashReportPolicy::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('cash-report.index') && ! $this->filled('bulan')) {
            $this->merge(['bulan' => Wib::now()->format('Y-m')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'bulan' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ];

        if (! $this->routeIs('cash-report.index')) {
            $rules['format'] = ['nullable', 'string', Rule::in(['csv', 'xlsx'])];
        }

        return $rules;
    }
}

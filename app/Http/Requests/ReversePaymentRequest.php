<?php

namespace App\Http\Requests;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;

class ReversePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payment = $this->route('payment');

        return $payment instanceof Payment && ($this->user()?->can('reverse', $payment) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan pembalikan wajib diisi.',
            'reason.string' => 'Alasan pembalikan tidak valid.',
            'reason.min' => 'Alasan pembalikan minimal 10 karakter.',
            'reason.max' => 'Alasan pembalikan maksimal 2000 karakter.',
        ];
    }
}

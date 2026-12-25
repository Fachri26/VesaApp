<?php

namespace App\Http\Requests;

use App\Models\BusinessProfile;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBusinessProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', BusinessProfile::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:2000'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'bank_account' => ['nullable', 'string', 'max:2000'],
            'default_payment_terms' => ['nullable', 'string', 'max:5000'],
            'default_warranty' => ['nullable', 'string', 'max:5000'],
            'default_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama usaha wajib diisi.',
            'address.required' => 'Alamat usaha wajib diisi.',
            'email.email' => 'Format email tidak valid.',
        ];
    }
}

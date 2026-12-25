<?php

namespace App\Http\Requests\Settings;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;

class UpdateThresholdSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', Setting::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'confirm_below' => ['required', 'integer', 'min:0', 'max:9223372036854775807'],
            'confirm_above' => ['required', 'integer', 'min:0', 'max:9223372036854775807'],
            'long_threshold' => ['required', 'integer', 'between:500,4096'],
            'max_questions' => ['required', 'integer', 'between:1,3'],
            'expire_hours' => ['required', 'integer', 'between:1,72'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ((int) $this->input('confirm_below') >= (int) $this->input('confirm_above')) {
                $validator->errors()->add('confirm_below', 'Ambang bawah harus lebih kecil dari ambang atas.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'confirm_below.required' => 'Ambang bawah wajib diisi.',
            'confirm_above.required' => 'Ambang atas wajib diisi.',
            'confirm_below.integer' => 'Ambang bawah harus berupa nominal rupiah bulat.',
            'confirm_above.integer' => 'Ambang atas harus berupa nominal rupiah bulat.',
            'long_threshold.between' => 'Batas panjang pesan harus antara 500 dan 4096 karakter.',
            'max_questions.between' => 'Jumlah pertanyaan maksimal harus antara 1 dan 3.',
            'expire_hours.between' => 'Masa berlaku konfirmasi harus antara 1 dan 72 jam.',
        ];
    }
}

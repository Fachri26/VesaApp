<?php

namespace App\Http\Requests\Settings;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;

class UpdateParserSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', Setting::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $raw = $this->input('technician_names');

        if (is_string($raw)) {
            $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
            $names = [];

            foreach ($lines as $line) {
                $trimmed = trim($line);

                if ($trimmed !== '') {
                    $names[] = $trimmed;
                }
            }

            $this->merge(['technician_names' => $names]);
        } elseif (is_array($raw)) {
            $names = [];

            foreach ($raw as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $names[] = trim($line);
                }
            }

            $this->merge(['technician_names' => $names]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'technician_names' => ['present', 'array', 'max:100'],
            'technician_names.*' => ['string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'technician_names.array' => 'Nama teknisi harus berupa daftar.',
            'technician_names.max' => 'Maksimal 100 nama teknisi.',
            'technician_names.*.max' => 'Nama teknisi maksimal 100 karakter.',
        ];
    }
}

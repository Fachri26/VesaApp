<?php

namespace App\Http\Requests\Settings;

use App\Models\Setting;
use App\Services\Settings\SettingsRepository;
use Illuminate\Foundation\Http\FormRequest;

class UpdateConflictSettingsRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    private const ALLOWED_KINDS = ['K1', 'K2', 'K3', 'K4', 'K5', 'K6', 'K7', 'K8', 'K9'];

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
            'options' => ['required', 'array', 'min:1'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $options = $this->input('options');

            if (! is_array($options)) {
                return;
            }

            $definitions = SettingsRepository::definitions();

            foreach ($options as $kind => $value) {
                $key = strtoupper((string) $kind);

                if (! in_array($key, self::ALLOWED_KINDS, true)) {
                    $validator->errors()->add("options.{$key}", "Opsi {$key} tidak dapat diatur.");

                    continue;
                }

                $definition = $definitions["conflict.{$key}"] ?? null;
                $allowed = is_array($definition['values'] ?? null) ? $definition['values'] : [];

                if (! is_string($value) || ! in_array($value, $allowed, true)) {
                    $validator->errors()->add("options.{$key}", "Nilai opsi {$key} tidak diizinkan.");
                }
            }
        });
    }
}

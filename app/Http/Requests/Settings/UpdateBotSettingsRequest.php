<?php

namespace App\Http\Requests\Settings;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBotSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', Setting::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('telegram_id')) {
            $this->merge(['telegram_id' => trim((string) $this->input('telegram_id'))]);
        }

        if ($this->has('chat_name')) {
            $name = trim((string) $this->input('chat_name'));
            $this->merge(['chat_name' => $name === '' ? null : $name]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'action' => ['required', Rule::in(['add', 'revoke'])],
            'telegram_id' => ['required', 'string', 'regex:/^[1-9]\d{0,18}$/'],
        ];

        if ($this->input('action') === 'add') {
            $rules['chat_name'] = ['nullable', 'string', 'max:100'];
        }

        return $rules;
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $raw = (string) $this->input('telegram_id', '');

            if ($raw === '' || ! preg_match('/^[1-9]\d{0,18}$/', $raw)) {
                return;
            }

            if (filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $validator->errors()->add('telegram_id', 'ID Telegram harus berupa bilangan bulat positif (bigint).');
            }
        });
    }

    public function messages(): array
    {
        return [
            'telegram_id.regex' => 'ID Telegram hanya boleh berisi angka (tanpa tanda baca atau spasi).',
            'action.in' => 'Aksi Telegram tidak dikenal.',
        ];
    }
}

<?php

namespace App\Http\Requests\Settings;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;

class UpdateReminderSettingsRequest extends FormRequest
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
            'morning_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'morning_enabled' => ['required', 'boolean'],
            'morning_empty_message' => ['required', 'boolean'],
            'catchup_window_hours' => ['required', 'integer', 'between:0,12'],
        ];
    }

    public function messages(): array
    {
        return [
            'morning_time.regex' => 'Jam pengingat harus berformat HH:MM 24 jam, misalnya 07:00.',
            'catchup_window_hours.between' => 'Batas susulan harus antara 0 dan 12 jam.',
        ];
    }
}

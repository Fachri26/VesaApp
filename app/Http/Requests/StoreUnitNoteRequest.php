<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreUnitNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('storeNote', $this->route('unit')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:2000'],
            'client_visible' => ['nullable', 'boolean'],
        ];
    }
}

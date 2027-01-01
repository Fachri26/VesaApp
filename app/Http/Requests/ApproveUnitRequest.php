<?php

namespace App\Http\Requests;

use App\Enums\UnitNoteChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApproveUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('approve', $this->route('unit')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'approved_amount' => ['required', 'integer', 'min:0', 'max:9223372036854775807'],
            'channel' => ['required', Rule::in(UnitNoteChannel::values())],
            'evidence' => ['nullable', 'string', 'max:2000'],
        ];
    }
}

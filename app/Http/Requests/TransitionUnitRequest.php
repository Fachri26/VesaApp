<?php

namespace App\Http\Requests;

use App\Enums\UnitNoteChannel;
use App\Enums\UnitStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransitionUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('transition', $this->route('unit')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(UnitStatus::values())],
            'version' => ['required', 'integer', 'min:1'],
            'approved_amount' => ['nullable', 'integer', 'min:0'],
            'channel' => ['nullable', Rule::in(UnitNoteChannel::values())],
            'evidence' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $amount = $this->input('approved_amount');

            $channel = $this->input('channel');

            if ($amount !== null && $amount !== '' && ($channel === null || $channel === '')) {
                $validator->errors()->add('channel', 'Saluran persetujuan wajib diisi bila nominal disetujui.');
            }

            if (($amount === null || $amount === '') && $channel !== null && $channel !== '') {
                $validator->errors()->add('channel', 'Saluran persetujuan hanya diisi bila nominal disetujui.');
            }
        });
    }
}

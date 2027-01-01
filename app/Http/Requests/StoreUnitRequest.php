<?php

namespace App\Http\Requests;

use App\Models\Unit;
use App\Services\Units\UnitChecklist;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class StoreUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Unit::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id')
                    ->whereNull('archived_at')
                    ->whereNull('merged_into_id'),
            ],
            'schedule_id' => ['nullable', 'integer', Rule::exists('schedules', 'id')->whereNull('deleted_at')],
            'checklist' => ['nullable', 'array'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $scheduleId = $this->input('schedule_id');
            $clientId = $this->input('client_id');

            if ($scheduleId !== null && $scheduleId !== '' && $clientId !== null && $clientId !== '') {
                $belongs = DB::table('schedules')
                    ->where('id', (int) $scheduleId)
                    ->where('client_id', (int) $clientId)
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $belongs) {
                    $validator->errors()->add('schedule_id', 'Jadwal harus milik klien yang dipilih.');
                }
            }

            if ($this->input('checklist') !== null) {
                try {
                    app(UnitChecklist::class)->validate($this->input('checklist'));
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('checklist', $exception->getMessage());
                }
            }
        });
    }
}

<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Models\Schedule;
use Illuminate\Validation\Rule;

class UpdateScheduleRequest extends StoreScheduleRequest
{
    public function authorize(): bool
    {
        $schedule = $this->route('schedule');

        return $schedule instanceof Schedule && ($this->user()?->can('update', $schedule) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'version' => ['required', 'integer', 'min:1'],
            'client_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id'),
            ],
        ]);
    }

    protected function validateContactOwnership($validator): void
    {
        parent::validateContactOwnership($validator);

        $schedule = $this->route('schedule');
        $clientId = $this->input('client_id');

        if (! $schedule instanceof Schedule || $clientId === null || $clientId === '' || (int) $clientId === (int) $schedule->client_id) {
            return;
        }

        $active = Client::query()
            ->whereKey((int) $clientId)
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->exists();

        if (! $active) {
            $validator->errors()->add('client_id', 'Klien yang dipilih sudah diarsipkan atau digabung.');
        }
    }
}

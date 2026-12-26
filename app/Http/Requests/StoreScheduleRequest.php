<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Models\Schedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Schedule::class) ?? false;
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
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')],
            'job_type' => ['required', Rule::in(['laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'])],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'duration_min' => ['required', 'integer', 'min:1', 'max:1440'],
            'time_exact' => ['nullable', 'boolean'],
            'window' => ['nullable', Rule::in(['pagi', 'siang', 'sore', 'malam'])],
            'location' => ['nullable', 'string', 'max:2000'],
            'problem' => ['nullable', 'string', 'max:5000'],
            'status' => [
                'required',
                Rule::in(['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'selesai', 'belum_sepakat']),
            ],
            'reminder_enabled' => ['nullable', 'boolean'],
            'confirm_overlap' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $this->validateContactOwnership($validator);
            $this->validateWindow($validator);
        });
    }

    protected function validateContactOwnership($validator): void
    {
        $contactId = $this->input('contact_id');
        $clientId = $this->input('client_id');

        if ($contactId === null || $contactId === '' || $clientId === null || $clientId === '') {
            return;
        }

        $belongs = Client::query()
            ->whereKey((int) $clientId)
            ->whereHas('contacts', fn ($query) => $query->whereKey((int) $contactId))
            ->exists();

        if (! $belongs) {
            $validator->errors()->add('contact_id', 'Kontak harus milik klien yang dipilih.');
        }
    }

    protected function validateWindow($validator): void
    {
        $status = (string) $this->input('status', '');
        $timeExact = filter_var($this->input('time_exact', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $needsWindow = $status !== 'belum_sepakat' && (! $timeExact || $status === 'tentatif');

        if ($needsWindow && ($this->input('window') === null || $this->input('window') === '')) {
            $validator->errors()->add('window', 'Pilih jendela waktu pagi, siang, sore, atau malam.');
        }
    }
}

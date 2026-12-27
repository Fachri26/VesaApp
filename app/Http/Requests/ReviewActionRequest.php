<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Models\ExpenseCategory;
use App\Models\Schedule;
use App\Policies\ReviewPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReviewActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && Gate::forUser($user)->allows('viewAny', ReviewPolicy::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $route = (string) $this->route()?->getName();

        if ($route === 'review.confirm') {
            return [
                'version' => ['required', 'integer', 'min:1'],
            ];
        }

        if ($route === 'review.destroy') {
            return [
                'version' => ['required', 'integer', 'min:1'],
                'reason' => ['nullable', 'string', 'max:2000'],
            ];
        }

        if ($route === 'review.resolve' || $route === 'conflicts.resolve') {
            return [
                'option' => ['required', 'string', 'max:1'],
                'note' => ['nullable', 'string', 'max:500'],
            ];
        }

        if ($route === 'review.replay') {
            return [
                'version' => ['nullable', 'integer', 'min:1'],
            ];
        }

        if ($route === 'review.ignore') {
            return [
                'version' => ['nullable', 'integer', 'min:1'],
                'reason' => ['nullable', 'string', 'max:500'],
            ];
        }

        if ($route === 'review.update') {
            $type = (string) $this->route('type');

            if ($type === 'schedule') {
                return [
                    'version' => ['required', 'integer', 'min:1'],
                    'client_id' => [
                        'required',
                        'integer',
                        Rule::exists('clients', 'id')->whereNull('archived_at')->whereNull('merged_into_id'),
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
                        'nullable',
                        Rule::in(['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat']),
                    ],
                    'reminder_enabled' => ['nullable', 'boolean'],
                ];
            }

            if ($type === 'expense') {
                return [
                    'version' => ['required', 'integer', 'min:1'],
                    'amount' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
                    'category_id' => [
                        'required',
                        'integer',
                        Rule::exists('expense_categories', 'id')->where('is_active', true),
                    ],
                    'spent_on' => ['required', 'date_format:Y-m-d'],
                    'item_name' => ['nullable', 'string', 'max:2000'],
                    'supplier' => ['nullable', 'string', 'max:2000'],
                    'notes' => ['nullable', 'string', 'max:2000'],
                    'status' => ['nullable', Rule::in(['sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'])],
                    'paid_on' => ['nullable', 'date_format:Y-m-d'],
                    'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')],
                    'schedule_id' => ['nullable', 'integer', Rule::exists('schedules', 'id')->whereNull('deleted_at')],
                ];
            }
        }

        return [];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $route = (string) $this->route()?->getName();

            if ($route === 'review.update' && (string) $this->route('type') === 'schedule') {
                $contactId = $this->input('contact_id');
                $clientId = $this->input('client_id');

                if ($contactId !== null && $contactId !== '' && $clientId !== null && $clientId !== '') {
                    $belongs = Client::query()
                        ->whereKey((int) $clientId)
                        ->whereHas('contacts', fn ($query) => $query->whereKey((int) $contactId))
                        ->exists();

                    if (! $belongs) {
                        $validator->errors()->add('contact_id', 'Kontak harus milik klien yang dipilih.');
                    }
                }

                $status = (string) $this->input('status', '');
                $timeExact = filter_var($this->input('time_exact', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
                $needsWindow = $status !== 'belum_sepakat' && (! $timeExact || $status === 'tentatif');

                if ($needsWindow && ($this->input('window') === null || $this->input('window') === '')) {
                    $validator->errors()->add('window', 'Pilih jendela waktu pagi, siang, sore, atau malam.');
                }
            }

            if ($route === 'review.update' && (string) $this->route('type') === 'expense') {
                $category = ExpenseCategory::query()->find((int) $this->input('category_id'));

                if ($category !== null && strtolower($category->name) === 'sparepart') {
                    $itemName = trim((string) $this->input('item_name', ''));

                    if ($itemName === '') {
                        $validator->errors()->add('item_name', 'Nama barang wajib diisi untuk kategori sparepart.');
                    }
                }

                $scheduleId = $this->input('schedule_id');
                $clientId = $this->input('client_id');

                if ($scheduleId !== null && $scheduleId !== '') {
                    if ($clientId === null || $clientId === '') {
                        $validator->errors()->add('schedule_id', 'Pilih klien terlebih dahulu sebelum memilih jadwal.');
                    } else {
                        $belongs = Schedule::query()
                            ->whereKey((int) $scheduleId)
                            ->where('client_id', (int) $clientId)
                            ->exists();

                        if (! $belongs) {
                            $validator->errors()->add('schedule_id', 'Jadwal harus milik klien yang dipilih.');
                        }
                    }
                }
            }
        });
    }
}

<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Policies\ClientMergePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MergeClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $primary = $this->route('client');
        $user = $this->user();

        if (! $primary instanceof Client || $user === null) {
            return false;
        }

        $duplicate = Client::query()->find((int) $this->input('duplicate_id'));
        $policy = app(ClientMergePolicy::class);

        $response = $this->routeIs('clients.merge.mark')
            ? $policy->markSuspect($user, $primary, $duplicate)
            : $policy->merge($user, $primary, $duplicate);

        return $response->allowed();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'duplicate_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id'),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $primary = $this->route('client');

                    if ($primary instanceof Client && (int) $primary->id === (int) $value) {
                        $fail('Klien duplikat tidak boleh sama dengan klien utama.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'duplicate_id.required' => 'Klien duplikat wajib dipilih.',
            'duplicate_id.integer' => 'Klien duplikat tidak valid.',
            'duplicate_id.exists' => 'Klien duplikat tidak ditemukan.',
        ];
    }
}

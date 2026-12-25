<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UpdateReceiptRequest extends StoreReceiptRequest
{
    public function authorize(): bool
    {
        $document = $this->route('document');

        return $document instanceof Document && ($this->user()?->can('update', $document) ?? false);
    }

    public function isFromPayments(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $document = $this->route('document');

        if (! $document instanceof Document || $document->type !== DocumentType::Receipt) {
            return ['version' => ['required', 'integer', 'min:1']];
        }

        $documentId = (int) $document->id;
        $versionRule = ['version' => ['required', 'integer', 'min:1']];

        $fromInvoice = DB::table('receipt_payments')
            ->join('payments', 'payments.id', '=', 'receipt_payments.payment_id')
            ->where('receipt_payments.receipt_id', $documentId)
            ->whereNotNull('payments.invoice_id')
            ->exists();

        if ($fromInvoice) {
            return array_merge($versionRule, [
                'issued_on' => ['required', 'date_format:Y-m-d'],
                'subject' => ['required', 'string', 'max:2000'],
                'purpose' => ['nullable', 'string', 'max:2000'],
                'notes' => ['nullable', 'string', 'max:5000'],
            ]);
        }

        $hasDetail = DB::table('receipt_details')->where('document_id', $documentId)->exists();
        $hasPivot = DB::table('receipt_payments')->where('receipt_id', $documentId)->exists();

        if (! $hasDetail && ! $hasPivot) {
            $rules = $this->directRules();
            unset($rules['payer_name'], $rules['category'], $rules['method']);
            $rules['subject'] = ['nullable', 'string', 'max:2000'];
            $rules['client_id'] = [
                'required',
                'integer',
                Rule::exists('clients', 'id')->whereNull('archived_at')->whereNull('merged_into_id'),
            ];
            $rules['contact_id'] = ['nullable', 'integer', Rule::exists('contacts', 'id')];
            $rules['schedule_id'] = ['nullable', 'integer', Rule::exists('schedules', 'id')->whereNull('deleted_at')];
            $rules['items'] = ['required', 'array', 'min:1', 'max:200'];
            $rules['items.*.id'] = [
                'nullable',
                'integer',
                Rule::exists('document_items', 'id')->where('document_id', $documentId),
            ];

            return array_merge($versionRule, $rules);
        }

        $rules = $this->directRules();
        $rules['items.*.id'] = [
            'nullable',
            'integer',
            Rule::exists('document_items', 'id')->where('document_id', $documentId),
        ];

        return array_merge($versionRule, $rules);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'version.required' => 'Versi dokumen wajib dikirim.',
            'version.integer' => 'Versi dokumen tidak valid.',
            'version.min' => 'Versi dokumen tidak valid.',
            'items.*.id.exists' => 'Item tidak berasal dari dokumen ini.',
        ];
    }
}

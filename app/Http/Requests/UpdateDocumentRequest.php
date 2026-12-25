<?php

namespace App\Http\Requests;

use App\Models\Document;
use Illuminate\Validation\Rule;

class UpdateDocumentRequest extends StoreDocumentRequest
{
    public function authorize(): bool
    {
        $document = $this->route('document');

        return $document instanceof Document && ($this->user()?->can('update', $document) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $document = $this->route('document');
        $documentId = $document instanceof Document ? (int) $document->id : 0;

        $rules = $this->commonRules();
        $rules['items.*.id'] = [
            'nullable',
            'integer',
            Rule::exists('document_items', 'id')->where('document_id', $documentId),
        ];

        return array_merge([
            'version' => ['required', 'integer', 'min:1'],
        ], $rules);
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

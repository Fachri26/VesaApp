<?php

namespace App\Services\Clients;

final readonly class MergePreview
{
    /**
     * @param  array{id: int, name: string}  $primary
     * @param  array{id: int, name: string}  $duplicate
     * @param  list<array{id: int, code: string, status: string, starts_at: string|null, deleted_at: string|null}>  $schedules
     * @param  list<array{id: int, code: string, amount: int, spent_on: string|null, item_name: string|null}>  $expenses
     * @param  list<array{id: int, type: string, subject: string|null, issued_on: string|null, total: int, version: int}>  $documents
     * @param  list<array{id: int, name: string}>  $contacts
     * @param  list<array{id: int, alias: string, contact_id: int}>  $aliases
     * @param  list<array{id: int, kind: string, entry_type: string, entry_id: int}>  $openConflicts
     * @param  list<array{id: int, code: string, amount: int, document_item_id: int, document_id: int|null, document_status: string|null}>  $heldExpenses
     * @param  list<array{id: int, type: string, number: string|null, status: string, subject: string|null, issued_on: string|null, total: int}>  $heldDocuments
     * @param  array{schedules: int, expenses: int, documents: int, contacts: int, held_expenses: int, held_documents: int}  $counts
     */
    public function __construct(
        public array $primary,
        public array $duplicate,
        public array $schedules,
        public array $expenses,
        public array $documents,
        public array $contacts,
        public array $aliases,
        public array $openConflicts,
        public array $heldExpenses,
        public array $heldDocuments,
        public array $counts,
        public bool $rejectedByK5,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'primary' => $this->primary,
            'duplicate' => $this->duplicate,
            'schedules' => $this->schedules,
            'expenses' => $this->expenses,
            'documents' => $this->documents,
            'contacts' => $this->contacts,
            'aliases' => $this->aliases,
            'open_conflicts' => $this->openConflicts,
            'held_expenses' => $this->heldExpenses,
            'held_documents' => $this->heldDocuments,
            'counts' => $this->counts,
            'rejected_by_k5' => $this->rejectedByK5,
        ];
    }
}

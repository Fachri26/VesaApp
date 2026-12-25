<?php

namespace App\Services\Entries;

use App\Enums\EntryType;
use App\Exceptions\Entries\ReferencedEntryException;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan K12: jadwal atau pengeluaran yang dirujuk dokumen bukan Draft
 * tidak dapat dihapus permanen, hanya dibatalkan dengan alasan, dan
 * tautan/ nominalnya dilindungi.
 */
class ReferencedEntryGuard
{
    /**
     * @return list<array{id: int, number: string|null, status: string, unlocked: bool}>
     */
    public function referencingDocuments(EntryType $type, int $id): array
    {
        if ($type === EntryType::Schedule) {
            return DB::table('documents')
                ->where('schedule_id', $id)
                ->where('status', '<>', 'Draft')
                ->orderBy('id')
                ->get(['id', 'number', 'status', 'unlocked_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'number' => $row->number !== null ? (string) $row->number : null,
                    'status' => (string) $row->status,
                    'unlocked' => $row->unlocked_at !== null,
                ])
                ->all();
        }

        if ($type === EntryType::Expense) {
            $documentItemId = DB::table('expenses')
                ->where('id', $id)
                ->value('document_item_id');

            if ($documentItemId === null) {
                return [];
            }

            return DB::table('document_items')
                ->join('documents', 'documents.id', '=', 'document_items.document_id')
                ->where('document_items.id', (int) $documentItemId)
                ->where('documents.status', '<>', 'Draft')
                ->orderBy('documents.id')
                ->get(['documents.id', 'documents.number', 'documents.status', 'documents.unlocked_at'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'number' => $row->number !== null ? (string) $row->number : null,
                    'status' => (string) $row->status,
                    'unlocked' => $row->unlocked_at !== null,
                ])
                ->all();
        }

        return [];
    }

    public function isReferenced(EntryType $type, int $id): bool
    {
        return $this->referencingDocuments($type, $id) !== [];
    }

    /**
     * Hapus permanen (force delete) selalu ditolak bila entri dirujuk dokumen bukan Draft.
     */
    public function assertDeletable(EntryType $type, int $id): void
    {
        $documents = $this->referencingDocuments($type, $id);

        if ($documents === []) {
            return;
        }

        $numbers = array_map(
            static fn (array $document): string => $document['number'] ?? 'Draft #'.$document['id'],
            $documents,
        );

        throw new ReferencedEntryException(
            'Entri dirujuk dokumen '.implode(', ', $numbers).' dan tidak dapat dihapus permanen. Batalkan dengan alasan sebagai gantinya.'
        );
    }

    /**
     * @return list<string>
     */
    public function documentNumbers(EntryType $type, int $id): array
    {
        return array_values(array_filter(array_map(
            static fn (array $document): ?string => $document['number'],
            $this->referencingDocuments($type, $id),
        ), static fn (?string $number): bool => $number !== null && $number !== ''));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function assertLinkedFieldsMutable(Expense $expense, array $changes): void
    {
        $documents = $this->referencingDocuments(EntryType::Expense, (int) $expense->id);

        if ($documents === []) {
            if (array_key_exists('document_item_id', $changes)
                && $this->normalizeId($changes['document_item_id']) !== $this->normalizeId($expense->document_item_id)) {
                $this->assertTargetItemMutable($this->normalizeId($changes['document_item_id']));
            }

            return;
        }

        if (array_key_exists('amount', $changes) && (int) $changes['amount'] !== (int) $expense->amount) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal pengeluaran yang tertaut dokumen final tidak dapat diubah.',
            ]);
        }

        if (array_key_exists('client_id', $changes) && $this->normalizeId($changes['client_id']) !== $this->normalizeId($expense->client_id)) {
            throw ValidationException::withMessages([
                'client_id' => 'Klien pengeluaran yang tertaut dokumen final tidak dapat diubah.',
            ]);
        }

        if (array_key_exists('schedule_id', $changes) && $this->normalizeId($changes['schedule_id']) !== $this->normalizeId($expense->schedule_id)) {
            throw ValidationException::withMessages([
                'schedule_id' => 'Jadwal pengeluaran yang tertaut dokumen final tidak dapat diubah.',
            ]);
        }

        if (array_key_exists('document_item_id', $changes) && $this->normalizeId($changes['document_item_id']) !== $this->normalizeId($expense->document_item_id)) {
            $allUnlocked = true;

            foreach ($documents as $document) {
                if (! $document['unlocked']) {
                    $allUnlocked = false;
                    break;
                }
            }

            if ($allUnlocked) {
                $this->assertTargetItemMutable($this->normalizeId($changes['document_item_id']));
            } else {
                throw ValidationException::withMessages([
                    'document_item_id' => 'Tautan item dokumen pengeluaran hanya dapat diubah saat dokumen Draft atau terbuka kuncinya.',
                ]);
            }
        }
    }

    private function assertTargetItemMutable(?int $documentItemId): void
    {
        if ($documentItemId === null) {
            return;
        }

        $targetDocument = DB::table('document_items')
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('document_items.id', $documentItemId)
            ->first(['documents.status', 'documents.unlocked_at']);

        if ($targetDocument !== null
            && (string) $targetDocument->status !== 'Draft'
            && $targetDocument->unlocked_at === null) {
            throw ValidationException::withMessages([
                'document_item_id' => 'Tautan item dokumen pengeluaran hanya dapat diubah saat dokumen Draft atau terbuka kuncinya.',
            ]);
        }
    }

    private function normalizeId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}

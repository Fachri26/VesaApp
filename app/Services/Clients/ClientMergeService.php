<?php

namespace App\Services\Clients;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Exceptions\Clients\InvalidMergeException;
use App\Models\Client;
use App\Models\ConflictCase;
use App\Models\Contact;
use App\Models\ContactAlias;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Schedule;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Settings\Settings;
use Illuminate\Support\Facades\DB;

class ClientMergeService
{
    public function __construct(
        private readonly EntryWriter $writer,
        private readonly AuditLogger $audit,
        private readonly ConflictCaseService $conflicts,
    ) {}

    public function preview(int $primaryId, int $duplicateId): MergePreview
    {
        [$primary, $duplicate] = $this->loadPair($primaryId, $duplicateId);
        $this->assertPairMergeable($primary, $duplicate);

        return $this->buildPreview($primary, $duplicate);
    }

    public function merge(int $primaryId, int $duplicateId, string $actor): MergeResult
    {
        return DB::transaction(function () use ($primaryId, $duplicateId, $actor): MergeResult {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Client::query()
                ->whereIn('id', array_values(array_unique([$primaryId, $duplicateId])))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $primary = $locked->get($primaryId);
            $duplicate = $locked->get($duplicateId);

            if (! $primary instanceof Client || ! $duplicate instanceof Client) {
                throw new InvalidMergeException('Klien utama atau duplikat tidak ditemukan.');
            }

            $this->assertPairMergeable($primary, $duplicate);

            if ($this->rejectedByK5OptionC($primary, $duplicate)) {
                throw new InvalidMergeException(
                    'Penggabungan ditolak karena kedua klien memiliki dokumen Terkirim dan pengaturan conflict.K5=C.',
                );
            }

            $preview = $this->buildPreview($primary, $duplicate);

            $movedContacts = [];
            $primaryContactIds = DB::table('client_contact')
                ->where('client_id', $primary->id)
                ->pluck('contact_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($preview->contacts as $contact) {
                if (in_array($contact['id'], $primaryContactIds, true)) {
                    continue;
                }

                DB::table('client_contact')->insertOrIgnore([
                    'client_id' => $primary->id,
                    'contact_id' => $contact['id'],
                ]);
                $primaryContactIds[] = $contact['id'];
                $movedContacts[] = $contact['id'];
            }

            $movedSchedules = [];

            foreach ($preview->schedules as $row) {
                $schedule = Schedule::withTrashed()->whereKey($row['id'])->lockForUpdate()->first();

                if (! $schedule instanceof Schedule) {
                    continue;
                }

                $this->writer->update(
                    $schedule,
                    (int) $schedule->version,
                    ['client_id' => $primary->id],
                    $actor,
                    'admin',
                );
                $movedSchedules[] = (int) $schedule->id;
            }

            $movedExpenses = [];

            foreach ($preview->expenses as $row) {
                $expense = Expense::withTrashed()->whereKey($row['id'])->lockForUpdate()->first();

                if (! $expense instanceof Expense) {
                    continue;
                }

                $this->writer->update(
                    $expense,
                    (int) $expense->version,
                    ['client_id' => $primary->id],
                    $actor,
                    'admin',
                );
                $movedExpenses[] = (int) $expense->id;
            }

            $movedDocuments = [];

            foreach ($preview->documents as $row) {
                $document = Document::query()->whereKey($row['id'])->lockForUpdate()->first();

                if (! $document instanceof Document) {
                    continue;
                }

                $changes = ['client_id' => $primary->id];

                if ($document->contact_id !== null && ! in_array((int) $document->contact_id, $primaryContactIds, true)) {
                    $changes['contact_id'] = null;
                }

                $this->writer->update(
                    $document,
                    (int) $document->version,
                    $changes,
                    $actor,
                    'admin',
                );
                $movedDocuments[] = (int) $document->id;
            }

            $duplicate->merged_into_id = $primary->id;
            $duplicate->archived_at = now('UTC');
            $duplicate->save();

            $heldExpenseIds = array_map(static fn (array $row): int => $row['id'], $preview->heldExpenses);
            $heldDocumentIds = array_map(static fn (array $row): int => $row['id'], $preview->heldDocuments);

            $counts = [
                'schedules' => count($movedSchedules),
                'expenses' => count($movedExpenses),
                'documents' => count($movedDocuments),
                'contacts' => count($movedContacts),
            ];

            $this->audit->log(
                $actor,
                'clients_merged',
                [
                    'primary_id' => (int) $primary->id,
                    'duplicate_id' => (int) $duplicate->id,
                    'counts' => $counts,
                    'moved' => [
                        'schedules' => $movedSchedules,
                        'expenses' => $movedExpenses,
                        'documents' => $movedDocuments,
                        'contacts' => $movedContacts,
                    ],
                    'held' => [
                        'expenses' => $heldExpenseIds,
                        'documents' => $heldDocumentIds,
                    ],
                ],
                'client',
                (int) $primary->id,
            );

            return new MergeResult(
                ['id' => (int) $primary->id, 'name' => (string) $primary->name],
                ['id' => (int) $duplicate->id, 'name' => (string) $duplicate->name],
                [
                    'schedules' => $movedSchedules,
                    'expenses' => $movedExpenses,
                    'documents' => $movedDocuments,
                    'contacts' => $movedContacts,
                ],
                [
                    'expenses' => $heldExpenseIds,
                    'documents' => $heldDocumentIds,
                ],
                $counts,
            );
        });
    }

    public function markSuspect(int $primaryId, int $duplicateId, string $actor): ConflictCase
    {
        if ($primaryId === $duplicateId) {
            throw new InvalidMergeException('Klien utama dan duplikat tidak boleh sama.');
        }

        $primary = Client::query()->find($primaryId);
        $duplicate = Client::query()->find($duplicateId);

        if (! $primary instanceof Client || ! $duplicate instanceof Client) {
            throw new InvalidMergeException('Klien utama atau duplikat tidak ditemukan.');
        }

        if ($primary->archived_at !== null || $primary->merged_into_id !== null) {
            throw new InvalidMergeException('Klien utama sudah diarsipkan atau ter-merge.');
        }

        if ($duplicate->merged_into_id !== null) {
            throw new InvalidMergeException('Klien duplikat sudah ter-merge.');
        }

        if ($this->isDescendantOf($primary, $duplicate)) {
            throw new InvalidMergeException('Penggabungan akan membentuk siklus merge.');
        }

        return $this->conflicts->open(
            ConflictKind::K5,
            EntryType::Client,
            (int) $primary->id,
            [
                'primary_id' => (int) $primary->id,
                'duplicate_id' => (int) $duplicate->id,
            ],
            null,
            $actor,
        );
    }

    /**
     * ID klien utama beserta seluruh klien yang ter-merge ke dalamnya (transitif).
     *
     * @return list<int>
     */
    public function historyClientIds(Client $client): array
    {
        $root = $client;
        $seen = [];

        while ($root->merged_into_id !== null) {
            if (isset($seen[$root->id])) {
                break;
            }

            $seen[$root->id] = true;
            $next = Client::query()->find($root->merged_into_id);

            if (! $next instanceof Client) {
                break;
            }

            $root = $next;
        }

        $ids = [(int) $root->id];
        $queue = [(int) $root->id];

        while ($queue !== []) {
            $parentId = array_shift($queue);
            $children = Client::query()
                ->where('merged_into_id', $parentId)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($children as $childId) {
                if (! in_array($childId, $ids, true)) {
                    $ids[] = $childId;
                    $queue[] = $childId;
                }
            }
        }

        return $ids;
    }

    /**
     * @return array{0: Client, 1: Client}
     */
    private function loadPair(int $primaryId, int $duplicateId): array
    {
        if ($primaryId === $duplicateId) {
            throw new InvalidMergeException('Klien utama dan duplikat tidak boleh sama.');
        }

        $primary = Client::query()->find($primaryId);
        $duplicate = Client::query()->find($duplicateId);

        if (! $primary instanceof Client || ! $duplicate instanceof Client) {
            throw new InvalidMergeException('Klien utama atau duplikat tidak ditemukan.');
        }

        return [$primary, $duplicate];
    }

    private function assertPairMergeable(Client $primary, Client $duplicate): void
    {
        if ((int) $primary->id === (int) $duplicate->id) {
            throw new InvalidMergeException('Klien utama dan duplikat tidak boleh sama.');
        }

        if ($primary->archived_at !== null || $primary->merged_into_id !== null) {
            throw new InvalidMergeException('Klien utama sudah diarsipkan atau ter-merge.');
        }

        if ($duplicate->merged_into_id !== null) {
            throw new InvalidMergeException('Klien duplikat sudah ter-merge.');
        }

        if ($this->isDescendantOf($primary, $duplicate)) {
            throw new InvalidMergeException('Penggabungan akan membentuk siklus merge.');
        }
    }

    private function isDescendantOf(Client $candidate, Client $ancestor): bool
    {
        $current = $candidate;
        $seen = [];

        while ($current->merged_into_id !== null) {
            if (isset($seen[$current->id])) {
                return false;
            }

            $seen[$current->id] = true;

            if ((int) $current->merged_into_id === (int) $ancestor->id) {
                return true;
            }

            $next = Client::query()->find($current->merged_into_id);

            if (! $next instanceof Client) {
                return false;
            }

            $current = $next;
        }

        return false;
    }

    private function rejectedByK5OptionC(Client $primary, Client $duplicate): bool
    {
        if ((string) Settings::get('conflict.K5') !== 'C') {
            return false;
        }

        $primarySent = Document::query()
            ->where('client_id', $primary->id)
            ->where('status', 'Terkirim')
            ->exists();
        $duplicateSent = Document::query()
            ->where('client_id', $duplicate->id)
            ->where('status', 'Terkirim')
            ->exists();

        return $primarySent && $duplicateSent;
    }

    private function buildPreview(Client $primary, Client $duplicate): MergePreview
    {
        $schedules = Schedule::withTrashed()
            ->where('client_id', $duplicate->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (Schedule $schedule): array => [
                'id' => (int) $schedule->id,
                'code' => (string) $schedule->code,
                'status' => $schedule->status?->value ?? (string) $schedule->status,
                'starts_at' => $schedule->starts_at?->toIso8601String(),
                'deleted_at' => $schedule->deleted_at?->toIso8601String(),
            ])
            ->all();

        $expenses = Expense::withTrashed()
            ->where('client_id', $duplicate->id)
            ->orderBy('id')
            ->get();

        $itemIds = $expenses->pluck('document_item_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        $nonDraftLinks = [];

        if ($itemIds !== []) {
            $rows = DB::table('document_items as di')
                ->join('documents as d', 'd.id', '=', 'di.document_id')
                ->whereIn('di.id', $itemIds)
                ->where('d.status', '<>', 'Draft')
                ->get(['di.id as item_id', 'd.id as document_id', 'd.status as document_status']);

            foreach ($rows as $row) {
                $nonDraftLinks[(int) $row->item_id] = [
                    'document_id' => (int) $row->document_id,
                    'document_status' => (string) $row->document_status,
                ];
            }
        }

        $movableExpenses = [];
        $heldExpenses = [];

        foreach ($expenses as $expense) {
            $itemId = $expense->document_item_id !== null ? (int) $expense->document_item_id : null;
            $link = $itemId !== null ? ($nonDraftLinks[$itemId] ?? null) : null;

            if ($link !== null) {
                $heldExpenses[] = [
                    'id' => (int) $expense->id,
                    'code' => (string) $expense->code,
                    'amount' => (int) $expense->amount,
                    'document_item_id' => (int) $itemId,
                    'document_id' => $link['document_id'],
                    'document_status' => $link['document_status'],
                ];

                continue;
            }

            $movableExpenses[] = [
                'id' => (int) $expense->id,
                'code' => (string) $expense->code,
                'amount' => (int) $expense->amount,
                'spent_on' => $expense->spent_on?->toDateString(),
                'item_name' => $expense->item_name,
            ];
        }

        $documents = Document::query()
            ->where('client_id', $duplicate->id)
            ->orderBy('id')
            ->get();

        $movableDocuments = [];
        $heldDocuments = [];

        foreach ($documents as $document) {
            if ($document->status?->value === 'Draft') {
                $movableDocuments[] = [
                    'id' => (int) $document->id,
                    'type' => $document->type?->value ?? (string) $document->type,
                    'subject' => $document->subject,
                    'issued_on' => $document->issued_on?->toDateString(),
                    'total' => (int) $document->total,
                    'version' => (int) $document->version,
                ];

                continue;
            }

            $heldDocuments[] = [
                'id' => (int) $document->id,
                'type' => $document->type?->value ?? (string) $document->type,
                'number' => $document->number,
                'status' => $document->status?->value ?? (string) $document->status,
                'subject' => $document->subject,
                'issued_on' => $document->issued_on?->toDateString(),
                'total' => (int) $document->total,
            ];
        }

        $duplicateContacts = $duplicate->contacts()->orderBy('contacts.id')->get();
        $primaryContactIds = $primary->contacts()->pluck('contacts.id')->map(static fn ($id): int => (int) $id)->all();
        $contactsToAttach = $duplicateContacts
            ->filter(static fn (Contact $contact): bool => ! in_array((int) $contact->id, $primaryContactIds, true))
            ->map(static fn (Contact $contact): array => ['id' => (int) $contact->id, 'name' => (string) $contact->name])
            ->values()
            ->all();

        $aliases = ContactAlias::query()
            ->whereIn('contact_id', $duplicateContacts->pluck('id')->all())
            ->orderBy('id')
            ->get()
            ->map(static fn (ContactAlias $alias): array => [
                'id' => (int) $alias->id,
                'alias' => (string) $alias->alias,
                'contact_id' => (int) $alias->contact_id,
            ])
            ->all();

        $openConflicts = $this->openConflictsFor(
            $primary,
            $duplicate,
            array_map(static fn (array $row): int => $row['id'], $schedules),
            array_map(static fn (array $row): int => $row['id'], $movableExpenses),
            array_map(static fn (array $row): int => $row['id'], $movableDocuments),
        );

        return new MergePreview(
            ['id' => (int) $primary->id, 'name' => (string) $primary->name],
            ['id' => (int) $duplicate->id, 'name' => (string) $duplicate->name],
            $schedules,
            $movableExpenses,
            $movableDocuments,
            $contactsToAttach,
            $aliases,
            $openConflicts,
            $heldExpenses,
            $heldDocuments,
            [
                'schedules' => count($schedules),
                'expenses' => count($movableExpenses),
                'documents' => count($movableDocuments),
                'contacts' => count($contactsToAttach),
                'held_expenses' => count($heldExpenses),
                'held_documents' => count($heldDocuments),
            ],
            $this->rejectedByK5OptionC($primary, $duplicate),
        );
    }

    /**
     * @param  list<int>  $scheduleIds
     * @param  list<int>  $expenseIds
     * @param  list<int>  $documentIds
     * @return list<array{id: int, kind: string, entry_type: string, entry_id: int}>
     */
    private function openConflictsFor(
        Client $primary,
        Client $duplicate,
        array $scheduleIds,
        array $expenseIds,
        array $documentIds,
    ): array {
        $cases = ConflictCase::query()
            ->whereNull('resolved_at')
            ->where(function ($query) use ($primary, $duplicate, $scheduleIds, $expenseIds, $documentIds): void {
                $query->where(function ($clientQuery) use ($primary, $duplicate): void {
                    $clientQuery->where('entry_type', EntryType::Client->value)
                        ->whereIn('entry_id', [(int) $primary->id, (int) $duplicate->id]);
                });

                if ($scheduleIds !== []) {
                    $query->orWhere(function ($inner) use ($scheduleIds): void {
                        $inner->where('entry_type', EntryType::Schedule->value)->whereIn('entry_id', $scheduleIds);
                    });
                }

                if ($expenseIds !== []) {
                    $query->orWhere(function ($inner) use ($expenseIds): void {
                        $inner->where('entry_type', EntryType::Expense->value)->whereIn('entry_id', $expenseIds);
                    });
                }

                if ($documentIds !== []) {
                    $query->orWhere(function ($inner) use ($documentIds): void {
                        $inner->where('entry_type', EntryType::Document->value)->whereIn('entry_id', $documentIds);
                    });
                }
            })
            ->orderBy('id')
            ->get();

        return $cases
            ->map(static fn (ConflictCase $case): array => [
                'id' => (int) $case->id,
                'kind' => $case->kind?->value ?? (string) $case->kind,
                'entry_type' => $case->entry_type?->value ?? (string) $case->entry_type,
                'entry_id' => (int) $case->entry_id,
            ])
            ->all();
    }
}

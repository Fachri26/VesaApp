<?php

namespace App\Services\Documents;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryVersionService;
use App\Services\Audit\VersionMismatchException;
use App\Services\Business\BusinessProfileService;
use App\Services\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

class DocumentDraftService
{
    public function __construct(
        private readonly EntryVersionService $versions,
        private readonly AuditLogger $audit,
        private readonly DocumentCalculator $calculator,
        private readonly DocumentDates $dates,
        private readonly SettingsRepository $settings,
        private readonly BusinessProfileService $profiles,
        private readonly DocumentStateMachine $state,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Document
    {
        $type = (string) $data['type'];
        $items = $this->normalizeItems($data['items'] ?? []);
        $discount = (int) ($data['discount'] ?? 0);
        $totals = $this->calculateTotals($items, $discount);
        $isInvoice = $type === DocumentType::Invoice->value;
        $profile = $this->profiles->profile();

        $attributes = [
            'type' => $type,
            'number' => null,
            'client_id' => (int) $data['client_id'],
            'contact_id' => $this->nullableId($data['contact_id'] ?? null),
            'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
            'source_quote_id' => null,
            'subject' => $this->nullableString($data['subject'] ?? null),
            'job_location' => $this->nullableString($data['job_location'] ?? null),
            'issued_on' => (string) $data['issued_on'],
            'due_on' => $isInvoice ? (string) $data['due_on'] : null,
            'discount' => $discount,
            'tax_percent' => '0',
            'total' => $totals->total,
            'status' => DocumentStatus::Draft->value,
            'version' => 1,
            'work_completed_on' => $isInvoice ? (string) $data['work_completed_on'] : null,
            'valid_until' => $isInvoice ? null : (string) $data['valid_until'],
            'estimated_days' => $isInvoice ? null : $this->nullableString($data['estimated_days'] ?? null),
            'payment_terms' => $isInvoice
                ? null
                : $this->defaultedText($data, 'payment_terms', $profile->default_payment_terms),
            'warranty' => $isInvoice
                ? null
                : $this->defaultedText($data, 'warranty', $profile->default_warranty),
            'notes' => $this->defaultedText($data, 'notes', $profile->default_payment_terms),
            'unlocked_at' => null,
            'unlocked_by' => null,
        ];

        return DB::transaction(function () use ($attributes, $items, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $document = new Document($attributes);
            $document->version = 1;
            $document->save();

            $this->insertItems($document, $items);

            $fresh = $this->loadDocument((int) $document->id);
            $snapshot = $this->snapshot($fresh);

            $this->versions->record($fresh, 1, 'admin', null, $snapshot);
            $this->audit->log(
                $actor->email,
                'document.created',
                ['after' => $snapshot],
                'document',
                (int) $fresh->id,
            );

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Document $document, array $data, User $actor): Document
    {
        $expectedVersion = (int) $data['version'];
        $items = $this->normalizeItems($data['items'] ?? []);
        $discount = (int) ($data['discount'] ?? 0);
        $totals = $this->calculateTotals($items, $discount);

        return DB::transaction(function () use ($document, $data, $expectedVersion, $items, $discount, $totals, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new VersionMismatchException('Dokumen tidak ditemukan.', null, null);
            }

            $isDraft = $locked->status === DocumentStatus::Draft;
            $isUnlocked = ! $isDraft && $locked->unlocked_at !== null;

            if (! $isDraft && ! $isUnlocked) {
                throw new DocumentLockedException('Dokumen terkunci. Buka kunci terlebih dahulu untuk menyunting.');
            }

            $currentVersion = (int) $locked->version;

            if ($currentVersion !== $expectedVersion) {
                throw new VersionMismatchException(
                    'Versi dokumen sudah berubah.',
                    $this->snapshot($this->loadDocument((int) $locked->id)),
                    $currentVersion,
                );
            }

            if ($isUnlocked) {
                $this->state->beginEdit((int) $locked->id, $actor->email, 'penyuntingan dokumen terbuka');
            }

            $before = $this->snapshot($this->loadDocument((int) $locked->id));
            $isInvoice = $locked->type === DocumentType::Invoice;

            $changes = [
                'client_id' => (int) $data['client_id'],
                'contact_id' => (int) $data['contact_id'],
                'schedule_id' => $this->nullableId($data['schedule_id'] ?? null),
                'subject' => $this->nullableString($data['subject'] ?? null),
                'job_location' => $this->nullableString($data['job_location'] ?? null),
                'issued_on' => (string) $data['issued_on'],
                'due_on' => $isInvoice ? (string) $data['due_on'] : null,
                'discount' => $discount,
                'tax_percent' => '0',
                'total' => $totals->total,
                'work_completed_on' => $isInvoice ? (string) $data['work_completed_on'] : null,
                'valid_until' => $isInvoice ? null : (string) $data['valid_until'],
                'estimated_days' => $isInvoice ? null : $this->nullableString($data['estimated_days'] ?? null),
                'notes' => $this->nullableString($data['notes'] ?? null),
            ];

            if (! $isInvoice) {
                $changes['payment_terms'] = $this->nullableString($data['payment_terms'] ?? null);
                $changes['warranty'] = $this->nullableString($data['warranty'] ?? null);
            }
            // Invoice tidak menyunting syarat/garansi lewat form; nilai hasil konversi penawaran dipertahankan.

            $locked->fill($changes);
            $locked->setAttribute('version', $currentVersion + 1);
            $locked->setAttribute('updated_at', CarbonImmutable::now('UTC'));
            $locked->save();

            $this->syncItems($locked, $items);

            $fresh = $this->loadDocument((int) $locked->id);
            $after = $this->snapshot($fresh);
            $diff = $this->diff($before, $after);

            $this->versions->record($fresh, $currentVersion + 1, 'admin', null, $after);
            $this->audit->log(
                $actor->email,
                'document.updated',
                $diff,
                'document',
                (int) $fresh->id,
            );

            return $fresh;
        });
    }

    public function deleteDraft(Document $document, User $actor): void
    {
        DB::transaction(function () use ($document, $actor): void {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new DocumentLockedException('Dokumen tidak ditemukan.');
            }

            if ($locked->status !== DocumentStatus::Draft) {
                throw new DocumentLockedException('Hanya dokumen Draft yang dapat dihapus.');
            }

            $before = $this->snapshot($this->loadDocument((int) $locked->id));

            // Item dihapus lebih dulu: trigger document_items_guard menolak cascade delete setelah induk hilang.
            DocumentItem::query()->where('document_id', $locked->id)->delete();
            $locked->delete();

            $this->audit->log(
                $actor->email,
                'document.deleted',
                ['before' => $before],
                'document',
                (int) $locked->id,
            );
        });
    }

    public function convertQuoteToInvoice(Document $quote, User $actor): Document
    {
        if ($quote->type !== DocumentType::Quote) {
            throw ValidationException::withMessages([
                'document' => 'Hanya penawaran yang dapat dijadikan invoice.',
            ]);
        }

        if ($this->isQuoteClosed($quote->status)) {
            throw ValidationException::withMessages([
                'document' => 'Penawaran yang ditolak atau kedaluwarsa tidak dapat dijadikan invoice.',
            ]);
        }

        return DB::transaction(function () use ($quote, $actor): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($quote->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document || $locked->type !== DocumentType::Quote) {
                throw ValidationException::withMessages([
                    'document' => 'Hanya penawaran yang dapat dijadikan invoice.',
                ]);
            }

            if ($this->isQuoteClosed($locked->status)) {
                throw ValidationException::withMessages([
                    'document' => 'Penawaran yang ditolak atau kedaluwarsa tidak dapat dijadikan invoice.',
                ]);
            }

            $client = Client::query()->findOrFail((int) $locked->client_id);
            $issuedOn = $this->dates->issuedOn();
            $dueOn = $this->dates->dueDate(
                $issuedOn,
                $client->default_due_days,
                (int) $this->settings->get('invoice.due_days'),
            );

            $items = $this->quoteItems($locked);
            $totals = $this->calculateTotals($items, (int) $locked->discount);

            $invoice = new Document([
                'type' => DocumentType::Invoice->value,
                'number' => null,
                'client_id' => (int) $locked->client_id,
                'contact_id' => $locked->contact_id !== null ? (int) $locked->contact_id : null,
                'schedule_id' => $locked->schedule_id !== null ? (int) $locked->schedule_id : null,
                'source_quote_id' => (int) $locked->id,
                'subject' => $locked->subject,
                'job_location' => $locked->job_location,
                'issued_on' => $issuedOn->toDateString(),
                'due_on' => $dueOn->toDateString(),
                'discount' => (int) $locked->discount,
                'tax_percent' => '0',
                'total' => $totals->total,
                'status' => DocumentStatus::Draft->value,
                'version' => 1,
                'work_completed_on' => null,
                'valid_until' => null,
                'estimated_days' => null,
                'payment_terms' => $locked->payment_terms,
                'warranty' => $locked->warranty,
                'notes' => $locked->notes,
                'unlocked_at' => null,
                'unlocked_by' => null,
            ]);
            $invoice->version = 1;
            $invoice->save();

            $this->insertItems($invoice, $items);

            $fresh = $this->loadDocument((int) $invoice->id);
            $snapshot = $this->snapshot($fresh);

            $this->versions->record($fresh, 1, 'admin', null, $snapshot);
            $this->audit->log(
                $actor->email,
                'quote_converted',
                [
                    'quote_id' => (int) $locked->id,
                    'invoice_id' => (int) $fresh->id,
                    'after' => $snapshot,
                ],
                'document',
                (int) $fresh->id,
            );

            return $fresh;
        });
    }

    public function loadDocument(int $documentId): Document
    {
        /** @var Document $document */
        $document = Document::query()
            ->with([
                'client',
                'contact',
                'schedule',
                'items' => static fn ($query) => $query->orderBy('position')->orderBy('id'),
            ])
            ->findOrFail($documentId);

        return $document;
    }

    /**
     * Ringkasan total dari data tersimpan (dihitung ulang server dengan DocumentCalculator).
     *
     * @return array{subtotal: int, discount: int, tax: int, total: int, lines: list<array{amount: int}>, rounding_delta: int}
     */
    public function summaryFor(Document $document): array
    {
        $items = $this->quoteItems($document);
        $totals = $this->calculator->calculate(
            array_map(static fn (array $item): array => ['qty' => $item['qty'], 'unit_price' => $item['unit_price']], $items),
            (int) $document->discount,
            '0',
        );

        return [
            'subtotal' => $totals->subtotal,
            'discount' => $totals->discount,
            'tax' => $totals->tax,
            'total' => $totals->total,
            'lines' => $totals->lines,
            'rounding_delta' => $totals->roundingDelta,
        ];
    }

    private function isQuoteClosed(DocumentStatus $status): bool
    {
        return $status === DocumentStatus::Ditolak || $status === DocumentStatus::Kedaluwarsa;
    }

    /**
     * Item mentah dari DB (qty tetap teks desimal, bukan float hasil cast model).
     *
     * @return list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>
     */
    private function quoteItems(Document $document): array
    {
        return DB::table('document_items')
            ->where('document_id', $document->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn ($row): array => [
                'id' => null,
                'type' => (string) $row->type,
                'description' => (string) $row->description,
                'qty' => $this->normalizeQty((string) $row->qty),
                'unit' => $row->unit !== null ? (string) $row->unit : null,
                'unit_price' => (int) $row->unit_price,
                'position' => (int) $row->position,
            ])
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @return list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>
     */
    private function normalizeItems(array $raw): array
    {
        $items = [];

        foreach (array_values($raw) as $position => $item) {
            $items[] = [
                'id' => isset($item['id']) && $item['id'] !== '' && $item['id'] !== null ? (int) $item['id'] : null,
                'type' => (string) $item['type'],
                'description' => trim((string) $item['description']),
                'qty' => $this->normalizeQty((string) $item['qty']),
                'unit' => $this->nullableString($item['unit'] ?? null),
                'unit_price' => (int) $item['unit_price'],
                'position' => $position,
            ];
        }

        return $items;
    }

    /**
     * @param  list<array{qty: string, unit_price: int}>  $items
     */
    private function calculateTotals(array $items, int $discount): DocumentTotals
    {
        try {
            return $this->calculator->calculate(
                array_map(static fn (array $item): array => [
                    'qty' => $item['qty'],
                    'unit_price' => $item['unit_price'],
                ], $items),
                $discount,
                '0',
            );
        } catch (InvalidArgumentException|OverflowException $exception) {
            $field = str_contains($exception->getMessage(), 'Diskon') ? 'discount' : 'items';

            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
    }

    /**
     * @param  list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>  $items
     */
    private function insertItems(Document $document, array $items): void
    {
        foreach ($items as $item) {
            DocumentItem::query()->create([
                'document_id' => $document->id,
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ]);
        }
    }

    /**
     * @param  list<array{id: int|null, type: string, description: string, qty: string, unit: string|null, unit_price: int, position: int}>  $items
     */
    private function syncItems(Document $document, array $items): void
    {
        $existing = DocumentItem::query()
            ->where('document_id', $document->id)
            ->get()
            ->keyBy('id');

        $keptIds = [];

        foreach ($items as $item) {
            $attributes = [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ];

            $itemId = $item['id'];

            if ($itemId !== null && $existing->has($itemId)) {
                $row = $existing->get($itemId);
                $row->fill($attributes);
                $row->save();
                $keptIds[] = $itemId;
            } else {
                $created = DocumentItem::query()->create($attributes + ['document_id' => $document->id]);
                $keptIds[] = (int) $created->id;
            }
        }

        $removed = $existing->keys()->map(static fn ($id): int => (int) $id)->diff($keptIds)->values()->all();

        if ($removed !== []) {
            DocumentItem::query()
                ->where('document_id', $document->id)
                ->whereIn('id', $removed)
                ->delete();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Document $document): array
    {
        $items = $this->quoteItems($document);

        return [
            'type' => $document->type?->value ?? (string) $document->type,
            'number' => $document->number,
            'client_id' => (int) $document->client_id,
            'contact_id' => $document->contact_id !== null ? (int) $document->contact_id : null,
            'schedule_id' => $document->schedule_id !== null ? (int) $document->schedule_id : null,
            'source_quote_id' => $document->source_quote_id !== null ? (int) $document->source_quote_id : null,
            'subject' => $document->subject,
            'job_location' => $document->job_location,
            'issued_on' => $document->issued_on?->toDateString(),
            'due_on' => $document->due_on?->toDateString(),
            'discount' => (int) $document->discount,
            'tax_percent' => '0',
            'total' => (int) $document->total,
            'status' => $document->status?->value ?? (string) $document->status,
            'version' => (int) $document->version,
            'work_completed_on' => $document->work_completed_on?->toDateString(),
            'valid_until' => $document->valid_until?->toDateString(),
            'estimated_days' => $document->estimated_days,
            'payment_terms' => $document->payment_terms,
            'warranty' => $document->warranty,
            'notes' => $document->notes,
            'items' => array_map(static fn (array $item): array => [
                'type' => $item['type'],
                'description' => $item['description'],
                'qty' => $item['qty'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'position' => $item['position'],
            ], $items),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $diff = [];

        foreach ($after as $field => $value) {
            $from = $before[$field] ?? null;

            if ($from !== $value || ! array_key_exists($field, $before)) {
                $diff[$field] = [
                    'from' => $from,
                    'to' => $value,
                ];
            }
        }

        return $diff;
    }

    private function normalizeQty(string $qty): string
    {
        $text = trim($qty);

        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        $text = ltrim($text, '0');

        if ($text === '' || $text[0] === '.') {
            $text = '0'.$text;
        }

        return $text;
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function defaultedText(array $data, string $key, ?string $default): ?string
    {
        if (! array_key_exists($key, $data)) {
            return $this->nullableString($default);
        }

        return $this->nullableString($data[$key]);
    }
}

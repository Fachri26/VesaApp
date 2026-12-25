<?php

namespace App\Services\Documents;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\Documents\DocumentLockedException;
use App\Models\Document;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryVersionService;
use App\Services\Payments\PaymentLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DocumentUnlockService
{
    public function __construct(
        private readonly DocumentDraftService $drafts,
        private readonly DocumentStateMachine $state,
        private readonly EntryVersionService $versions,
        private readonly AuditLogger $audit,
        private readonly PaymentLedger $ledger,
    ) {}

    public function unlock(Document $document, string $reason, User|string $actor): Document
    {
        $cleanReason = trim($reason);

        if (mb_strlen($cleanReason) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan buka kunci minimal 10 karakter.',
            ]);
        }

        $actorEmail = $this->actorEmail($actor);

        return DB::transaction(function () use ($document, $cleanReason, $actorEmail): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Document) {
                throw new InvalidArgumentException('Dokumen tidak ditemukan.');
            }

            $status = $locked->status?->value ?? (string) $locked->status;

            if ($status === DocumentStatus::Draft->value) {
                throw new DocumentLockedException('Dokumen Draft tidak dapat dibuka kuncinya.');
            }

            if ($locked->unlocked_at !== null) {
                throw new DocumentLockedException('Dokumen sudah dibuka kuncinya.');
            }

            $this->state->unlock((int) $locked->id, $actorEmail, $cleanReason);

            $fresh = $this->drafts->loadDocument((int) $locked->id);

            $this->versions->record($fresh, (int) $fresh->version, 'admin', null, $fresh->attributesToArray());

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveUnlockedDraft(Document $document, array $data, User $actor): Document
    {
        $fresh = $document->fresh();

        if (! $fresh instanceof Document) {
            throw new DocumentLockedException('Dokumen tidak ditemukan.');
        }

        $status = $fresh->status?->value ?? (string) $fresh->status;

        if ($status === DocumentStatus::Draft->value || $fresh->unlocked_at === null) {
            throw new DocumentLockedException('Dokumen belum dibuka kuncinya.');
        }

        return $this->drafts->update($fresh, $data, $actor);
    }

    public function replaceWithNewDocument(Document $document, User|string $actor, string $reason): Document
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan wajib diisi.',
            ]);
        }

        $actorUser = $this->actorUser($actor);
        $actorEmail = (string) $actorUser->email;

        return DB::transaction(function () use ($document, $actorUser, $actorEmail, $cleanReason): Document {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            $old = Document::query()->whereKey($document->getKey())->lockForUpdate()->first();

            if (! $old instanceof Document) {
                throw new InvalidArgumentException('Dokumen tidak ditemukan.');
            }

            $status = $old->status?->value ?? (string) $old->status;
            $type = $old->type?->value ?? (string) $old->type;

            if ($status === DocumentStatus::Draft->value) {
                throw ValidationException::withMessages([
                    'document' => 'Dokumen Draft tidak perlu diganti dengan dokumen baru.',
                ]);
            }

            if ($old->unlocked_at !== null) {
                throw ValidationException::withMessages([
                    'document' => 'Finalkan ulang atau lanjutkan penyuntingan sebelum mengganti dokumen.',
                ]);
            }

            $receiptDetail = null;

            if ($type === DocumentType::Invoice->value) {
                if ($status === DocumentStatus::Dibatalkan->value) {
                    throw ValidationException::withMessages([
                        'document' => 'Invoice yang sudah dibatalkan tidak dapat diganti lagi.',
                    ]);
                }

                if ($this->ledger->net((int) $old->id) !== 0) {
                    throw ValidationException::withMessages([
                        'document' => 'Invoice yang masih memiliki pembayaran bersih tidak dapat diganti dengan dokumen baru. Balikkan pembayaran terlebih dahulu.',
                    ]);
                }

                $targetStatus = DocumentStatus::Dibatalkan->value;
            } elseif ($type === DocumentType::Receipt->value) {
                if (DB::table('receipt_payments')->where('receipt_id', $old->id)->exists()) {
                    throw ValidationException::withMessages([
                        'document' => 'Kwitansi yang merujuk pembayaran tidak dapat diganti dengan dokumen baru. Buka kunci untuk koreksi.',
                    ]);
                }

                $receiptDetail = DB::table('receipt_details')->where('document_id', $old->id)->first();
                $targetStatus = DocumentStatus::Dibatalkan->value;
            } else {
                $targetStatus = DocumentStatus::Ditolak->value;
            }

            $rawItems = DB::table('document_items')
                ->where('document_id', $old->id)
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            $issuedOn = $old->issued_on?->toDateString() ?? now('Asia/Jakarta')->toDateString();
            $isInvoice = $type === DocumentType::Invoice->value;
            $isDirectReceipt = $type === DocumentType::Receipt->value && $receiptDetail !== null;
            $items = $rawItems->map(static fn ($item): array => [
                'type' => (string) $item->type,
                'description' => (string) $item->description,
                'qty' => (string) $item->qty,
                'unit' => $item->unit !== null ? (string) $item->unit : null,
                'unit_price' => (int) $item->unit_price,
            ])->all();

            $data = [
                'type' => $type,
                'client_id' => $old->client_id !== null ? (int) $old->client_id : null,
                'contact_id' => $old->contact_id !== null ? (int) $old->contact_id : null,
                'schedule_id' => $old->schedule_id !== null ? (int) $old->schedule_id : null,
                'subject' => $old->subject,
                'job_location' => $old->job_location,
                'issued_on' => $issuedOn,
                'due_on' => $isInvoice
                    ? ($old->due_on?->toDateString() ?? $issuedOn)
                    : null,
                'work_completed_on' => $isInvoice
                    ? ($old->work_completed_on?->toDateString() ?? $issuedOn)
                    : null,
                'valid_until' => $isInvoice
                    ? null
                    : ($old->valid_until?->toDateString() ?? $issuedOn),
                'estimated_days' => $old->estimated_days,
                'payment_terms' => $old->payment_terms,
                'warranty' => $old->warranty,
                'notes' => $old->notes,
                'discount' => (int) $old->discount,
                'items' => $items,
            ];

            if ($isDirectReceipt) {
                $data['receipt_details'] = [
                    'payer_name' => $receiptDetail->payer_name,
                    'category' => $receiptDetail->category,
                    'method' => $receiptDetail->method,
                ];
                $data['amount'] = (int) $old->total;
            }

            $created = $this->drafts->create($data, $actorUser);

            $this->state->transition((int) $old->id, $targetStatus, $actorEmail, $cleanReason);

            $this->audit->log(
                $actorEmail,
                'document.replaced',
                [
                    'from_status' => $status,
                    'to_status' => $targetStatus,
                    'new_document_id' => (int) $created->id,
                    'reason' => $cleanReason,
                ],
                'document',
                (int) $old->id,
            );

            return $this->drafts->loadDocument((int) $created->id);
        });
    }

    private function actorEmail(User|string $actor): string
    {
        if ($actor instanceof User) {
            return (string) $actor->email;
        }

        $email = trim($actor);

        if ($email === '') {
            throw new InvalidArgumentException('Aktor wajib diisi.');
        }

        return $email;
    }

    private function actorUser(User|string $actor): User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        $user = User::query()->where('email', trim($actor))->first();

        if (! $user instanceof User) {
            throw new InvalidArgumentException('Aktor tidak ditemukan.');
        }

        return $user;
    }
}

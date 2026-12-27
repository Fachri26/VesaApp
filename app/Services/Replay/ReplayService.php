<?php

namespace App\Services\Replay;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Enums\MessageStatus;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Audit\EntryVersionService;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\Detection\SimilarityDetector as K1SimilarityDetector;
use App\Services\Entries\ReferencedEntryGuard;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use App\Services\Parser\Ai\AiInvalidOutputException;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Header\HeaderParseException;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use App\Services\Parser\Time\ConversationContext;
use App\Services\Schedules\ScheduleConflictException;
use App\Services\Schedules\ScheduleWriter;
use App\Services\Settings\Settings;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\Processing\PermanentProcessingException;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ReplayService
{
    public const PREVIEW_TTL_MINUTES = 30;

    public function __construct(
        private readonly ConversationHeaderParser $headers,
        private readonly Masker $masker,
        private readonly AiParser $ai,
        private readonly DecisionEngine $engine,
        private readonly K1SimilarityDetector $similarity,
        private readonly ConflictCaseService $conflicts,
        private readonly EntryWriter $entries,
        private readonly EntryVersionService $versions,
        private readonly ReplayDraftMapper $mapper,
        private readonly ScheduleWriter $schedules,
        private readonly ExpenseWriter $expenses,
        private readonly ReferencedEntryGuard $referenced,
    ) {}

    public function preview(EntryType $entryType, int $entryId, string $actor = 'system'): ReplayPreview
    {
        if (! in_array($entryType, [EntryType::Schedule, EntryType::Expense], true)) {
            throw new InvalidArgumentException('Jenis entri ini tidak dapat diproses ulang.');
        }

        [$entry, $message] = $this->sourceEntry($entryType, $entryId);
        $this->assertReplayableMessage($message);

        if ($this->isBotActor($actor) && $this->referenced->isReferenced($entryType, $entryId)) {
            throw new ReplayUnavailableException('entri dirujuk dokumen final; proses ulang hanya lewat persetujuan admin di web');
        }

        $entryVersion = (int) $entry->getAttribute('version');
        $lockKey = $this->activeKey($entryType, $entryId);

        if ($this->hasOpenK2($entryType, $entryId)) {
            throw new ReplayUnavailableException('masih ada proses ulang tertunda');
        }

        $lockedParseResultId = Cache::get($lockKey);

        if ($lockedParseResultId !== null) {
            if ($this->isActivePreview((int) $lockedParseResultId, $entryType, $entryId, $entryVersion)) {
                throw new ReplayUnavailableException('masih ada proses ulang tertunda');
            }

            Cache::forget($lockKey);
        }

        try {
            $parsed = $this->parseMessage($message);
        } catch (AiUnavailableException $exception) {
            if ($message->status === MessageStatus::Gagal) {
                DB::table('pesan_masuk')->where('id', $message->id)->update(['last_error' => 'ai_unavailable']);
            }

            throw $exception;
        } catch (PermanentProcessingException $exception) {
            throw new ReplayUnavailableException('hasil proses ulang tidak valid; ubah manual', $exception);
        }

        $draft = is_array($parsed['decision']->entryDraft) ? $parsed['decision']->entryDraft : [];

        if ($draft === []) {
            throw new ReplayUnavailableException('hasil proses ulang belum jelas; ubah manual');
        }

        $newType = $this->mapper->typeForDraft($draft);
        $typeChanged = $newType !== $entryType;
        $oldSnapshot = $this->versions->latestSnapshot($entryType, $entryId) ?? $entry->attributesToArray();

        if ($typeChanged) {
            $newChanges = $this->mapper->changes($newType, $draft);
            $diff = $this->mapper->typeChangeDiff($entryType, $oldSnapshot, $newType, $newChanges);
        } else {
            $newChanges = $this->mapper->changes($entryType, $draft, $entry);
            $diff = $this->mapper->diff($entryType, $oldSnapshot, $newChanges);
        }

        $parseResultId = $this->storeParseResult(
            $message,
            $parsed['aiEntries'],
            $parsed['maskedText'],
            $parsed['confidence'],
        );

        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(self::PREVIEW_TTL_MINUTES);
        $hashSource = [
            'mode' => 'entry',
            'entry_type' => $entryType->value,
            'entry_id' => $entryId,
            'entry_version' => $entryVersion,
            'parse_result_id' => $parseResultId,
            'type_changed' => $typeChanged,
            'changes' => $typeChanged ? [] : $newChanges,
        ];
        $payloadHash = $this->hashPayload($hashSource);
        $conflictCaseId = null;

        if (! $typeChanged && ! $diff->isEmpty() && $this->versions->wasManuallyEdited($entryType, $entryId)) {
            $manualColumns = $this->versions->manuallyEditedColumns($entryType, $entryId);
            $case = $this->conflicts->open(
                ConflictKind::K2,
                $entryType,
                $entryId,
                [
                    'source' => 'replay',
                    'entry_type' => $entryType->value,
                    'candidate_id' => $entryId,
                    'entry_version' => $entryVersion,
                    'new' => $draft,
                    'changes' => $newChanges,
                    'diff' => $diff->toArray(),
                    'manually_edited_columns' => $manualColumns,
                    'payload_hash' => $payloadHash,
                    'parse_result_id' => $parseResultId,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
                $parseResultId,
                $actor,
            );
            $conflictCaseId = (int) $case->id;
        }

        $meta = [
            'mode' => 'entry',
            'entry_type' => $entryType->value,
            'entry_id' => $entryId,
            'entry_version' => $entryVersion,
            'parse_result_id' => $parseResultId,
            'payload_hash' => $payloadHash,
            'hash_source' => $hashSource,
            'draft' => $draft,
            'changes' => $typeChanged ? [] : $newChanges,
            'type_changed' => $typeChanged,
            'type_new' => $newType->value,
            'diff' => $diff->toArray(),
            'expires_at' => $expiresAt->toIso8601String(),
            'conflict_case_id' => $conflictCaseId,
            'actor' => $actor,
        ];
        $this->writeReplayMeta($parseResultId, $meta);

        if ($conflictCaseId !== null) {
            Cache::forget($lockKey);
        } else {
            Cache::put($lockKey, $parseResultId, $expiresAt);
        }

        return new ReplayPreview(
            $entryId,
            $entryType,
            $entryVersion,
            $parseResultId,
            $payloadHash,
            $diff,
            $expiresAt,
            $typeChanged,
            $conflictCaseId,
            (int) $message->id,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(ReplayPreview $preview, string $actor = 'system', bool $confirmTypeChange = false): array
    {
        return DB::transaction(function () use ($preview, $actor, $confirmTypeChange): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $row = DB::table('parse_results')->where('id', $preview->parseResultId)->lockForUpdate()->first();

            if ($row === null) {
                throw new StaleReplayPreviewException;
            }

            $result = $this->decodeResult($row->result);
            $meta = is_array($result['_replay'] ?? null) ? $result['_replay'] : null;

            if ($meta === null) {
                throw new StaleReplayPreviewException;
            }

            $metaEntryId = isset($meta['entry_id']) && $meta['entry_id'] !== null ? (int) $meta['entry_id'] : null;
            $metaVersion = (int) ($meta['entry_version'] ?? 0);

            if ((string) ($meta['entry_type'] ?? '') !== $preview->entryType->value
                || $metaEntryId !== $preview->entryId
                || $metaVersion !== $preview->entryVersion
                || ! hash_equals((string) ($meta['payload_hash'] ?? ''), $preview->payloadHash)) {
                throw new StaleReplayPreviewException;
            }

            $hashSource = is_array($meta['hash_source'] ?? null) ? $meta['hash_source'] : null;

            if ($hashSource === null || ! hash_equals($this->hashPayload($hashSource), $preview->payloadHash)) {
                throw new StaleReplayPreviewException;
            }

            if (! empty($meta['applied_at'])) {
                throw new StaleReplayPreviewException('pratinjau proses ulang sudah diterapkan');
            }

            if (! empty($meta['cancelled_at'])) {
                throw new StaleReplayPreviewException;
            }

            $now = CarbonImmutable::now('UTC');
            $storedExpires = CarbonImmutable::parse((string) ($meta['expires_at'] ?? ''), 'UTC')->setTimezone('UTC');

            if ($now->greaterThanOrEqualTo($storedExpires) || $now->greaterThanOrEqualTo($preview->expiresAt)) {
                throw new StaleReplayPreviewException('pratinjau proses ulang kedaluwarsa; ulangi pratinjau');
            }

            $mode = (string) ($meta['mode'] ?? 'entry');

            if ($mode === 'failed_message') {
                return $this->applyFailedMessage($preview, $meta, $actor);
            }

            if (! empty($meta['conflict_case_id'])) {
                throw new ReplayUnavailableException('proses ulang menunggu keputusan admin pada kasus K2');
            }

            if ($preview->entryId === null) {
                throw new StaleReplayPreviewException;
            }

            if ($this->isBotActor($actor) && $this->referenced->isReferenced($preview->entryType, $preview->entryId)) {
                throw new ReplayUnavailableException('entri dirujuk dokumen final; proses ulang hanya lewat persetujuan admin di web');
            }

            if ((bool) ($meta['type_changed'] ?? false)) {
                if (! $confirmTypeChange) {
                    throw new ReplayUnavailableException('jenis entri berubah; pilih buat entri baru atau batalkan');
                }

                $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];

                if ($draft === []) {
                    throw new InvalidArgumentException('Data hasil proses ulang tidak lengkap.');
                }

                $newType = $this->mapper->typeForDraft($draft);
                $created = $this->createFromDraft($newType, $draft, '', $preview->parseResultId, $actor);
                $info = [
                    'action' => 'created',
                    'entry_type' => $newType->value,
                    'entry_id' => (int) $created->getKey(),
                    'entry_code' => (string) $created->getAttribute('code'),
                    'version' => 1,
                    'type_changed' => true,
                    'message' => 'Entri baru dibuat.',
                ];
                $this->markApplied($preview->parseResultId, $info);
                Cache::forget($this->activeKey($preview->entryType, $preview->entryId));

                return $info;
            }

            $entry = $this->findEntry($preview->entryType, $preview->entryId);

            if ($entry->trashed()) {
                throw new StaleReplayPreviewException('entri sudah dihapus; ulangi pratinjau');
            }

            if ((int) $entry->getAttribute('version') !== $preview->entryVersion) {
                throw new StaleReplayPreviewException('versi entri sudah berubah; ulangi pratinjau');
            }

            $changes = is_array($meta['changes'] ?? null) ? $meta['changes'] : [];

            try {
                $updated = $this->entries->update(
                    $entry,
                    $preview->entryVersion,
                    $changes,
                    $actor,
                    'replay',
                    $preview->parseResultId,
                );
            } catch (VersionMismatchException $exception) {
                throw new StaleReplayPreviewException('versi entri sudah berubah; ulangi pratinjau', $exception);
            }

            $newVersion = (int) $updated->getAttribute('version');
            $noChange = $newVersion === $preview->entryVersion;
            $info = [
                'action' => $noChange ? 'no_change' : 'updated',
                'entry_type' => $preview->entryType->value,
                'entry_id' => (int) $entry->getKey(),
                'entry_code' => (string) $updated->getAttribute('code'),
                'version' => $newVersion,
                'message' => $noChange ? 'tidak ada perubahan' : 'Proses ulang diterapkan.',
            ];
            $this->markApplied($preview->parseResultId, $info);
            Cache::forget($this->activeKey($preview->entryType, $preview->entryId));

            return $info;
        });
    }

    public function discard(ReplayPreview $preview): void
    {
        $row = DB::table('parse_results')->where('id', $preview->parseResultId)->first();

        if ($row !== null) {
            $result = $this->decodeResult($row->result);

            if (is_array($result['_replay'] ?? null)) {
                $result['_replay']['cancelled_at'] = CarbonImmutable::now('UTC')->toIso8601String();

                DB::table('parse_results')
                    ->where('id', $preview->parseResultId)
                    ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
        }

        if ($preview->entryId !== null) {
            Cache::forget($this->activeKey($preview->entryType, $preview->entryId));
        } elseif ($preview->pesanMasukId !== null) {
            Cache::forget($this->failedKey($preview->pesanMasukId));
        }
    }

    public function replayFailedMessage(int $pesanMasukId, string $actor = 'system'): ReplayPreview|Decision|null
    {
        $message = IncomingMessage::query()->find($pesanMasukId);

        if (! $message instanceof IncomingMessage) {
            throw new InvalidArgumentException('Pesan masuk tidak ditemukan.');
        }

        $this->assertReplayableMessage($message);

        if ($message->status !== MessageStatus::Gagal) {
            throw new ReplayUnavailableException('hanya pesan berstatus gagal yang dapat diproses ulang');
        }

        $failedKey = $this->failedKey($pesanMasukId);
        $lockedParseResultId = Cache::get($failedKey);

        if ($lockedParseResultId !== null) {
            if ($this->isActiveFailedPreview((int) $lockedParseResultId, $pesanMasukId)) {
                throw new ReplayUnavailableException('masih ada proses ulang tertunda');
            }

            Cache::forget($failedKey);
        }

        try {
            $parsed = $this->parseMessage($message);
        } catch (AiUnavailableException) {
            DB::table('pesan_masuk')->where('id', $pesanMasukId)->update(['last_error' => 'ai_unavailable']);

            return null;
        } catch (PermanentProcessingException $exception) {
            DB::table('pesan_masuk')->where('id', $pesanMasukId)->update([
                'status' => MessageStatus::Gagal->value,
                'lease_until' => null,
                'last_error' => $exception->reasonCode,
            ]);

            return null;
        }

        $decision = $parsed['decision'];
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];
        $clear = $decision->outcome === Decision::OUTCOME_SIMPAN_LANGSUNG
            || ($decision->outcome === Decision::OUTCOME_BELUM_SEPAKAT
                && ($draft['jenis'] ?? null) === 'jadwal'
                && is_numeric($draft['client_id'] ?? null)
                && (int) $draft['client_id'] > 0);

        if (! $clear) {
            $parseResultId = $this->storeParseResult(
                $message,
                $parsed['aiEntries'],
                $parsed['maskedText'],
                $parsed['confidence'],
            );

            if ($decision->outcome === Decision::OUTCOME_TANYA) {
                app(ConfirmationService::class)->open(
                    (int) $message->telegram_id,
                    (int) ($message->chat_id ?? $message->telegram_id),
                    (int) $message->id,
                    $parseResultId,
                    $decision,
                );
            }

            return $decision;
        }

        $newType = $this->mapper->typeForDraft($draft);
        $changes = $this->mapper->changes($newType, $draft);
        $diff = $this->mapper->diff($newType, [], $changes);
        $forcedStatus = $decision->outcome === Decision::OUTCOME_BELUM_SEPAKAT ? 'belum_sepakat' : '';
        $parseResultId = $this->storeParseResult(
            $message,
            $parsed['aiEntries'],
            $parsed['maskedText'],
            $parsed['confidence'],
        );
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(self::PREVIEW_TTL_MINUTES);
        $hashSource = [
            'mode' => 'failed_message',
            'message_id' => (int) $message->id,
            'parse_result_id' => $parseResultId,
            'forced_status' => $forcedStatus,
            'changes' => $changes,
        ];
        $payloadHash = $this->hashPayload($hashSource);
        $meta = [
            'mode' => 'failed_message',
            'message_id' => (int) $message->id,
            'entry_type' => $newType->value,
            'entry_id' => null,
            'entry_version' => 0,
            'parse_result_id' => $parseResultId,
            'payload_hash' => $payloadHash,
            'hash_source' => $hashSource,
            'draft' => $draft,
            'changes' => $changes,
            'forced_status' => $forcedStatus,
            'diff' => $diff->toArray(),
            'expires_at' => $expiresAt->toIso8601String(),
            'actor' => $actor,
        ];
        $this->writeReplayMeta($parseResultId, $meta);
        Cache::put($this->failedKey((int) $message->id), $parseResultId, $expiresAt);

        return new ReplayPreview(
            null,
            $newType,
            0,
            $parseResultId,
            $payloadHash,
            $diff,
            $expiresAt,
            false,
            null,
            (int) $message->id,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function applyFailedMessage(ReplayPreview $preview, array $meta, string $actor): array
    {
        $messageId = (int) ($meta['message_id'] ?? $preview->pesanMasukId ?? 0);
        $message = IncomingMessage::query()->whereKey($messageId)->lockForUpdate()->first();

        if (! $message instanceof IncomingMessage) {
            throw new StaleReplayPreviewException;
        }

        $this->assertReplayableMessage($message);

        if ($message->status !== MessageStatus::Gagal) {
            throw new StaleReplayPreviewException('pesan sudah diproses; ulangi pratinjau');
        }

        $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];

        if ($draft === []) {
            throw new InvalidArgumentException('Data hasil proses ulang tidak lengkap.');
        }

        $newType = $this->mapper->typeForDraft($draft);
        $created = $this->createFromDraft(
            $newType,
            $draft,
            (string) ($meta['forced_status'] ?? ''),
            $preview->parseResultId,
            $actor,
        );

        DB::table('pesan_masuk')
            ->where('id', $messageId)
            ->update([
                'status' => MessageStatus::Selesai->value,
                'processed_at' => CarbonImmutable::now('UTC'),
                'lease_until' => null,
                'last_error' => null,
            ]);

        $info = [
            'action' => 'created',
            'entry_type' => $newType->value,
            'entry_id' => (int) $created->getKey(),
            'entry_code' => (string) $created->getAttribute('code'),
            'version' => 1,
            'message_id' => $messageId,
            'message' => 'Entri baru dibuat.',
        ];
        $this->markApplied($preview->parseResultId, $info);
        Cache::forget($this->failedKey($messageId));

        return $info;
    }

    private function createFromDraft(
        EntryType $type,
        array $draft,
        string $forcedStatus,
        int $parseResultId,
        string $actor,
    ): Model {
        if ($type === EntryType::Expense) {
            $status = $forcedStatus !== ''
                ? $forcedStatus
                : (($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar');

            if (! in_array($status, ['sudah_dibayar', 'belum_dibayar', 'menunggu_konfirmasi'], true)) {
                $status = 'sudah_dibayar';
            }

            return $this->expenses->createFromBot(
                ExpenseDraft::fromArray($draft),
                $status,
                'replay',
                $parseResultId,
                $actor,
            );
        }

        $status = $forcedStatus;

        if ($status === '') {
            $draftStatus = $draft['status'] ?? null;
            $status = is_string($draftStatus) && in_array($draftStatus, ['terjadwal', 'tentatif', 'menunggu_konfirmasi', 'belum_sepakat'], true)
                ? $draftStatus
                : ((bool) ($draft['tentative'] ?? false) ? 'tentatif' : 'terjadwal');
        }

        try {
            return $this->schedules->createFromBot(
                EntryDraft::fromArray($draft),
                $status,
                'replay',
                $parseResultId,
                $actor,
            );
        } catch (ScheduleConflictException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @return array{0: Schedule|Expense, 1: IncomingMessage}
     */
    private function sourceEntry(EntryType $type, int $entryId): array
    {
        $entry = $this->findEntry($type, $entryId);

        if ($entry->trashed()) {
            throw new InvalidArgumentException('Entri sudah dihapus.');
        }

        $parseResultId = $entry->getAttribute('parse_result_id');

        if ($parseResultId === null) {
            throw new ReplayUnavailableException;
        }

        $messageId = DB::table('parse_results')->where('id', (int) $parseResultId)->value('message_id');

        if ($messageId === null) {
            throw new ReplayUnavailableException;
        }

        $message = IncomingMessage::query()->find((int) $messageId);

        if (! $message instanceof IncomingMessage) {
            throw new ReplayUnavailableException;
        }

        return [$entry, $message];
    }

    private function findEntry(EntryType $type, int $entryId): Schedule|Expense
    {
        $entry = match ($type) {
            EntryType::Schedule => Schedule::withTrashed()->find($entryId),
            EntryType::Expense => Expense::withTrashed()->find($entryId),
            default => null,
        };

        if (! $entry instanceof Schedule && ! $entry instanceof Expense) {
            throw new InvalidArgumentException('Entri tidak ditemukan.');
        }

        return $entry;
    }

    private function assertReplayableMessage(IncomingMessage $message): void
    {
        if ($message->status === MessageStatus::Dilewati
            || $message->raw_text === null
            || trim((string) $message->raw_text) === '') {
            throw new ReplayUnavailableException;
        }
    }

    /**
     * @return array{decision: Decision, aiEntries: list<array<string, mixed>>, maskedText: string, confidence: float}
     */
    private function parseMessage(IncomingMessage $message): array
    {
        $rawText = (string) ($message->raw_text ?? '');
        $receivedAt = $message->received_at !== null
            ? CarbonImmutable::instance($message->received_at)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');
        $technicians = array_values(array_filter(
            array_map('strval', (array) Settings::get('parser.technician_names')),
            static fn (string $name): bool => trim($name) !== '',
        ));

        try {
            $conversation = $this->headers->parse($rawText, new HeaderContext($receivedAt, $technicians));
        } catch (HeaderParseException $exception) {
            throw new PermanentProcessingException('header_tidak_valid', $exception);
        }

        $clients = DB::table('clients')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->get(['id', 'name', 'address']);
        $knownClients = [];
        $addresses = [];

        foreach ($clients as $client) {
            $knownClients[(int) $client->id] = (string) $client->name;

            if (is_string($client->address) && trim($client->address) !== '') {
                $addresses[] = trim($client->address);
            }
        }

        $maskContext = new MaskContext(
            $knownClients,
            array_values(array_unique($addresses)),
            $technicians,
        );
        $masked = $this->masker->maskForAi($conversation, $maskContext);
        $clientPlaceholders = array_values(array_filter(
            array_keys($masked->placeholders),
            static fn (string $token): bool => str_starts_with($token, 'KLIEN-'),
        ));
        $categories = $this->activeAiCategories();

        try {
            $result = $this->ai->parse(new AiParseRequest(
                $masked,
                Wib::fromUtc($receivedAt)->startOfDay(),
                $clientPlaceholders,
                $categories,
            ));
        } catch (AiInvalidOutputException $exception) {
            throw new PermanentProcessingException('invalid_output', $exception);
        }

        $restored = $this->masker->restore($result->toArray(), $maskContext);
        $restoreAmbiguities = is_array($restored['_restore_ambiguities'] ?? null)
            ? array_values(array_filter($restored['_restore_ambiguities'], 'is_string'))
            : [];
        $entries = is_array($restored['entries'] ?? null)
            ? array_values(array_filter($restored['entries'], 'is_array'))
            : [];
        $ambiguities = array_values(array_unique(array_merge(
            $masked->ambiguities,
            $conversation->ambiguities,
            $restoreAmbiguities,
        )));
        $parsed = new ParsedEntry(
            $entries,
            $masked->placeholders,
            $ambiguities,
            null,
            $result->exceedsMaxEntries,
        );
        $context = ConversationContext::fromConversation(
            $conversation,
            $receivedAt,
            $this->similarity,
            is_string($message->content_hash) ? $message->content_hash : null,
        );
        $decision = $this->engine->decide($parsed, $context);

        return [
            'decision' => $decision,
            'aiEntries' => $result->entries,
            'maskedText' => $masked->auditText,
            'confidence' => $result->confidence,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    private function storeParseResult(
        IncomingMessage $message,
        array $entries,
        string $maskedText,
        float $confidence,
    ): int {
        return (int) DB::table('parse_results')->insertGetId([
            'message_id' => $message->id,
            'result' => json_encode(
                ['entries' => $entries],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
            'masked_text' => $maskedText,
            'confidence' => max(0.0, min(1.0, $confidence)),
            'created_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function writeReplayMeta(int $parseResultId, array $meta): void
    {
        $row = DB::table('parse_results')->where('id', $parseResultId)->first();
        $result = $row !== null ? $this->decodeResult($row->result) : ['entries' => []];
        $result['_replay'] = $meta;

        DB::table('parse_results')
            ->where('id', $parseResultId)
            ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function markApplied(int $parseResultId, array $info): void
    {
        $row = DB::table('parse_results')->where('id', $parseResultId)->first();

        if ($row === null) {
            return;
        }

        $result = $this->decodeResult($row->result);

        if (! is_array($result['_replay'] ?? null)) {
            return;
        }

        $result['_replay']['applied_at'] = CarbonImmutable::now('UTC')->toIso8601String();
        $result['_replay']['applied_result'] = $info;

        DB::table('parse_results')
            ->where('id', $parseResultId)
            ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResult(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function hashPayload(array $source): string
    {
        $this->sortRecursive($source);

        return hash('sha256', json_encode(
            $source,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function sortRecursive(array &$value): void
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortRecursive($item);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function activeAiCategories(): array
    {
        $allowed = array_values(array_map(
            static fn (mixed $value): string => (string) $value,
            (array) config('ai.schema.kategori', []),
        ));
        $active = ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('name');
        $result = [];

        foreach ($active as $name) {
            $normalized = mb_strtolower(trim((string) $name));
            $aiName = $normalized === 'material instalasi' ? 'material' : $normalized;

            if (in_array($aiName, $allowed, true)) {
                $result[] = $aiName;
            }
        }

        $result = array_values(array_unique($result));

        return $result === [] ? $allowed : $result;
    }

    private function hasOpenK2(EntryType $type, int $id): bool
    {
        return DB::table('conflict_cases')
            ->where('kind', ConflictKind::K2->value)
            ->where('entry_type', $type->value)
            ->where('entry_id', $id)
            ->whereNull('resolved_at')
            ->exists();
    }

    private function isActivePreview(int $parseResultId, EntryType $type, int $id, int $entryVersion): bool
    {
        $row = DB::table('parse_results')->where('id', $parseResultId)->first(['result']);

        if ($row === null) {
            return false;
        }

        $result = $this->decodeResult($row->result);
        $meta = is_array($result['_replay'] ?? null) ? $result['_replay'] : null;

        if ($meta === null || ! empty($meta['applied_at']) || ! empty($meta['cancelled_at'])) {
            return false;
        }

        if ((string) ($meta['mode'] ?? '') !== 'entry'
            || (string) ($meta['entry_type'] ?? '') !== $type->value
            || (int) ($meta['entry_id'] ?? 0) !== $id
            || (int) ($meta['entry_version'] ?? 0) !== $entryVersion) {
            return false;
        }

        $expiresAt = $meta['expires_at'] ?? null;

        if (! is_string($expiresAt) || $expiresAt === '') {
            return false;
        }

        return CarbonImmutable::now('UTC')->lessThan(
            CarbonImmutable::parse($expiresAt, 'UTC')->setTimezone('UTC'),
        );
    }

    private function isActiveFailedPreview(int $parseResultId, int $messageId): bool
    {
        $row = DB::table('parse_results')->where('id', $parseResultId)->first(['result']);

        if ($row === null) {
            return false;
        }

        $result = $this->decodeResult($row->result);
        $meta = is_array($result['_replay'] ?? null) ? $result['_replay'] : null;

        if ($meta === null || ! empty($meta['applied_at']) || ! empty($meta['cancelled_at'])) {
            return false;
        }

        if ((string) ($meta['mode'] ?? '') !== 'failed_message'
            || (int) ($meta['message_id'] ?? 0) !== $messageId) {
            return false;
        }

        $expiresAt = $meta['expires_at'] ?? null;

        if (! is_string($expiresAt) || $expiresAt === '') {
            return false;
        }

        return CarbonImmutable::now('UTC')->lessThan(
            CarbonImmutable::parse($expiresAt, 'UTC')->setTimezone('UTC'),
        );
    }

    private function activeKey(EntryType $type, int $id): string
    {
        return 'replay:active:'.$type->value.':'.$id;
    }

    private function failedKey(int $messageId): string
    {
        return 'replay:failed:'.$messageId;
    }

    private function isBotActor(string $actor): bool
    {
        return preg_match('/^\d+$/', trim($actor)) === 1;
    }
}

<?php

namespace App\Services\Bot\Handlers;

use App\Enums\EntryType;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Models\ConflictCase;
use App\Models\IncomingMessage;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Parser\Ai\AiUnavailableException;
use App\Services\Replay\ReplayService;
use App\Services\Telegram\ConfirmationService;

final class ReplayCallbackHandler
{
    public function __construct(
        private readonly ReplayService $replay,
        private readonly ConflictCaseService $conflicts,
        private readonly ConfirmationService $confirmations,
    ) {}

    public function handle(
        IncomingMessage $message,
        EntryType $entryType,
        int $entryId,
        ?string $entryCode = null,
    ): string {
        $actor = (string) $message->telegram_id;

        try {
            $preview = $this->replay->preview($entryType, $entryId, $actor);
        } catch (ReplayUnavailableException|StaleReplayPreviewException $exception) {
            return $exception->getMessage();
        } catch (AiUnavailableException) {
            return 'AI sedang tidak tersedia; tidak ada perubahan.';
        }

        if ($preview->conflictCaseId !== null) {
            return 'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.';
        }

        if (! $preview->typeChanged && $preview->diff->isEmpty()) {
            $this->replay->discard($preview);

            return 'tidak ada perubahan.';
        }

        $this->confirmations->openReplayPreview(
            (int) $message->telegram_id,
            (int) ($message->chat_id ?? $message->telegram_id),
            (int) $message->id,
            $preview,
            $entryCode,
        );

        return $preview->typeChanged
            ? 'Perbandingan perubahan jenis entri dikirim. Pilih buat entri baru atau batalkan.'
            : 'Perbandingan proses ulang dikirim. Konfirmasi untuk menerapkan.';
    }

    public function startForK7Case(
        IncomingMessage $message,
        ConflictCase $case,
        ?string $entryCode = null,
    ): string {
        if ($case->resolved_at !== null) {
            throw new ConflictAlreadyResolvedException;
        }

        $actor = (string) $message->telegram_id;
        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $entryType = $case->entry_type;
        $entryId = (int) ($case->entry_id ?? 0);
        $prefix = $entryCode !== null && trim($entryCode) !== ''
            ? "Sudah tercatat sebagai {$entryCode}. "
            : '';

        if (! in_array($entryType, [EntryType::Schedule, EntryType::Expense], true) || $entryId < 1) {
            $proposed['replay_handled'] = true;
            $proposed['result_action'] = 'tidak_ada_entri';
            $case->proposed = $proposed;
            $case->save();
            $this->conflicts->resolve((int) $case->id, 'B', $actor);

            return $prefix.'Tidak ada entri untuk diproses ulang.';
        }

        try {
            $preview = $this->replay->preview($entryType, $entryId, $actor);
        } catch (ReplayUnavailableException|StaleReplayPreviewException|AiUnavailableException $exception) {
            $message = $exception instanceof AiUnavailableException
                ? 'AI sedang tidak tersedia; tidak ada perubahan.'
                : $exception->getMessage();
            $proposed['replay_handled'] = true;
            $proposed['result_action'] = 'gagal';
            $proposed['result_message'] = $message;
            $case->proposed = $proposed;
            $case->save();
            $this->conflicts->resolve((int) $case->id, 'B', $actor);

            return $message;
        }

        $proposed['replay_handled'] = true;
        $proposed['replay_parse_result_id'] = $preview->parseResultId;

        if ($preview->conflictCaseId !== null) {
            $proposed['result_action'] = 'k2';
            $proposed['conflict_case_id'] = $preview->conflictCaseId;
            $case->proposed = $proposed;
            $case->save();
            $this->conflicts->resolve((int) $case->id, 'B', $actor);

            return 'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.';
        }

        if (! $preview->typeChanged && $preview->diff->isEmpty()) {
            $this->replay->discard($preview);
            $proposed['result_action'] = 'tidak_ada_perubahan';
            $case->proposed = $proposed;
            $case->save();
            $this->conflicts->resolve((int) $case->id, 'B', $actor);

            return $prefix.'Proses ulang: tidak ada perubahan.';
        }

        $proposed['result_action'] = 'pratinjau';
        $case->proposed = $proposed;
        $case->save();
        $this->conflicts->resolve((int) $case->id, 'B', $actor);

        $this->confirmations->openReplayPreview(
            (int) $message->telegram_id,
            (int) ($message->chat_id ?? $message->telegram_id),
            (int) $message->id,
            $preview,
            $entryCode,
        );

        return $prefix.($preview->typeChanged
            ? 'Perbandingan perubahan jenis entri dikirim. Pilih buat entri baru atau batalkan.'
            : 'Perbandingan proses ulang dikirim. Konfirmasi untuk menerapkan.');
    }
}

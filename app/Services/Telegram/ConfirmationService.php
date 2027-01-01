<?php

namespace App\Services\Telegram;

use App\Enums\ConfirmationState;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Exceptions\Replay\ReplayUnavailableException;
use App\Exceptions\Replay\StaleReplayPreviewException;
use App\Jobs\ProcessIncomingMessage;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Models\PendingConfirmation;
use App\Models\Schedule;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\ExpenseReplyFormatter;
use App\Services\Bot\Handlers\CancelEntryHandler;
use App\Services\Bot\Handlers\ReplayCallbackHandler;
use App\Services\Bot\ScheduleReplyFormatter;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\ConflictOption;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Replay\ReplayPreview;
use App\Services\Replay\ReplayService;
use App\Services\Schedules\ScheduleConflictException;
use App\Services\Schedules\ScheduleService;
use App\Services\Schedules\ScheduleWriter;
use App\Services\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ConfirmationService
{
    public const NOTICE = 'Belum dikonfirmasi. Bila tidak dijawab, entri tampil di web untuk ditinjau admin.';

    public const STALE_TEXT = 'tombol ini sudah tidak berlaku';

    public const SUPERSEDED_NOTICE = 'Konfirmasi sebelumnya yang belum dijawab dipindahkan ke web untuk ditinjau admin.';

    /**
     * @var list<string>
     */
    public const APPROVAL_WORDS = ['oke', 'ok', 'ya', 'siap', 'setuju', 'betul'];

    /**
     * @var list<string>
     */
    public const REJECTION_WORDS = ['batal', 'tidak', 'salah'];

    public const RESULT_APPROVED = 'approved';

    public const RESULT_REJECTED = 'rejected';

    public const RESULT_STALE = 'stale';

    public const RESULT_FORBIDDEN = 'forbidden';

    public const RESULT_ANSWERED = 'answered';

    public const RESULT_EDIT = 'edit';

    public const RESULT_UNSUPPORTED = 'unsupported';

    public function __construct(
        private readonly ScheduleWriter $schedules,
        private readonly ScheduleReplyFormatter $replies,
        private readonly Outbox $outbox,
        private readonly ExpenseWriter $expenses,
        private readonly ExpenseReplyFormatter $expenseReplies,
        private readonly ConflictCaseService $conflicts,
        private readonly EntryWriter $entries,
        private readonly ReplayService $replay,
        private readonly ScheduleService $scheduleService,
        private readonly CancelEntryHandler $cancelEntry,
        private readonly AuditLogger $audit,
    ) {}

    public function open(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        ?int $parseResultId,
        Decision $decision,
        ?int $botMessageId = null,
    ): PendingConfirmation {
        return DB::transaction(function () use ($telegramId, $chatId, $pesanMasukId, $parseResultId, $decision, $botMessageId): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => $botMessageId ?? 0,
                'pesan_masuk_id' => $pesanMasukId,
                'parse_result_id' => $parseResultId,
                'payload' => '{}',
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $now->addHours($expireHours),
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $payload = $this->buildPayload($decision, $parseResultId, $id);

            DB::table('pending_confirmations')
                ->where('id', $id)
                ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            [$text, $buttons] = $this->questionMessage($decision, $payload);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $text,
                    'buttons' => $buttons,
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function openReminderResponse(
        IncomingMessage $message,
        array $payload,
        string $question,
    ): PendingConfirmation {
        return DB::transaction(function () use ($message, $payload, $question): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $telegramId = (int) $message->telegram_id;
            $chatId = (int) ($message->chat_id ?? $message->telegram_id);
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => 0,
                'pesan_masuk_id' => (int) $message->id,
                'parse_result_id' => null,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $now->addHours($expireHours),
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $question."\n\n".self::NOTICE,
                    'buttons' => [
                        [
                            ['text' => 'Ya, lanjutkan', 'callback_data' => "c:{$id}:ya"],
                            ['text' => 'Batalkan', 'callback_data' => "c:{$id}:batal"],
                        ],
                    ],
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    public function openDuplicatePasteQuestion(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        int $conflictCaseId,
        ?string $entryCode,
    ): PendingConfirmation {
        return DB::transaction(function () use ($telegramId, $chatId, $pesanMasukId, $conflictCaseId, $entryCode): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => 0,
                'pesan_masuk_id' => $pesanMasukId,
                'parse_result_id' => null,
                'payload' => '{}',
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $now->addHours($expireHours),
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $code = is_string($entryCode) && trim($entryCode) !== '' ? trim($entryCode) : null;
            $text = $code !== null
                ? "Pesan ini sudah tercatat sebagai {$code}. Apa yang ingin dilakukan?"
                : 'Pesan ini sudah tercatat. Apa yang ingin dilakukan?';
            $buttons = [
                [
                    ['text' => 'Abaikan', 'callback_data' => "c:{$id}:pilih:a"],
                    ['text' => 'Proses ulang', 'callback_data' => "c:{$id}:pilih:b"],
                ],
            ];
            $payload = [
                'jenis' => 'k7_duplikat',
                'conflict_case_id' => $conflictCaseId,
                'entry_code' => $code,
                'questions' => [
                    [
                        'field' => 'k7',
                        'text' => $text,
                        'buttons' => array_merge(...$buttons),
                        'priority' => 1,
                    ],
                ],
                'reminded' => false,
                'round' => 1,
            ];

            DB::table('pending_confirmations')
                ->where('id', $id)
                ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $text."\n\n".self::NOTICE,
                    'buttons' => $buttons,
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    public function openReplayPreview(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        ReplayPreview $preview,
        ?string $entryCode = null,
    ): PendingConfirmation {
        return DB::transaction(function () use ($telegramId, $chatId, $pesanMasukId, $preview, $entryCode): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => 0,
                'pesan_masuk_id' => $pesanMasukId,
                'parse_result_id' => $preview->parseResultId,
                'payload' => '{}',
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $preview->expiresAt,
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $code = is_string($entryCode) && trim($entryCode) !== '' ? trim($entryCode) : null;
            $header = $code !== null ? "Proses ulang {$code}" : 'Proses ulang';
            $lines = $preview->diff->lines();
            $body = $lines !== [] ? implode("\n", $lines) : 'tidak ada perubahan';
            $text = "{$header}\n\n{$body}";

            if ($preview->typeChanged) {
                $text .= "\n\nJenis entri berubah. Pilih \"Buat entri baru\" atau \"Batalkan\".";
                $buttons = [[
                    ['text' => 'Buat entri baru', 'callback_data' => "c:{$id}:pilih:baru"],
                    ['text' => 'Batalkan', 'callback_data' => "c:{$id}:batal"],
                ]];
            } else {
                $buttons = [[
                    ['text' => 'Terapkan', 'callback_data' => "c:{$id}:ya"],
                    ['text' => 'Batalkan', 'callback_data' => "c:{$id}:batal"],
                ]];
            }

            $payload = [
                'jenis' => 'replay',
                'replay' => $preview->toArray(),
                'parse_result_id' => $preview->parseResultId,
                'entry_code' => $code,
                'questions' => [
                    [
                        'field' => 'replay',
                        'text' => $text,
                        'buttons' => array_merge(...$buttons),
                        'priority' => 1,
                    ],
                ],
                'reminded' => false,
                'round' => 1,
            ];

            DB::table('pending_confirmations')
                ->where('id', $id)
                ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $text."\n\n".self::NOTICE,
                    'buttons' => $buttons,
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    public function openK1Question(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        int $conflictCaseId,
        array $draft,
        ?string $candidateCode,
        ?int $parseResultId,
    ): PendingConfirmation {
        return DB::transaction(function () use ($telegramId, $chatId, $pesanMasukId, $conflictCaseId, $draft, $candidateCode, $parseResultId): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => 0,
                'pesan_masuk_id' => $pesanMasukId,
                'parse_result_id' => $parseResultId,
                'payload' => '{}',
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $now->addHours($expireHours),
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $jenis = (string) ($draft['jenis'] ?? 'jadwal');
            $labels = ConflictOption::k1ButtonLabels($jenis);
            $code = is_string($candidateCode) && trim($candidateCode) !== '' ? trim($candidateCode) : null;
            $subject = $jenis === 'pengeluaran' ? 'Pengeluaran mirip' : 'Jadwal mirip';
            $text = $code !== null
                ? "{$subject} sudah tercatat sebagai {$code}. Apa yang ingin dilakukan?"
                : "{$subject} sudah tercatat. Apa yang ingin dilakukan?";
            $buttons = [[
                [
                    'text' => $labels[ConflictOption::K1_BUTTON_UBAH],
                    'callback_data' => "c:{$id}:pilih:".ConflictOption::K1_BUTTON_UBAH,
                ],
                [
                    'text' => $labels[ConflictOption::K1_BUTTON_TAMBAH],
                    'callback_data' => "c:{$id}:pilih:".ConflictOption::K1_BUTTON_TAMBAH,
                ],
                [
                    'text' => $labels[ConflictOption::K1_BUTTON_ABAIKAN],
                    'callback_data' => "c:{$id}:pilih:".ConflictOption::K1_BUTTON_ABAIKAN,
                ],
            ]];
            $payload = [
                'jenis' => 'k1_mirip',
                'entry' => $draft,
                'entry_jenis' => $jenis,
                'parse_result_id' => $parseResultId,
                'reasons' => ['bentrok'],
                'kind' => 'K1',
                'conflict_case_id' => $conflictCaseId,
                'entry_code' => $code,
                'questions' => [
                    [
                        'field' => 'k1',
                        'text' => $text,
                        'buttons' => array_merge(...$buttons),
                        'priority' => 1,
                    ],
                ],
                'reminded' => false,
                'round' => 1,
            ];

            DB::table('pending_confirmations')
                ->where('id', $id)
                ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $text."\n\n".self::NOTICE,
                    'buttons' => $buttons,
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    public function openK6Question(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        int $conflictCaseId,
        ?string $candidateCode,
        ?int $parseResultId,
    ): PendingConfirmation {
        return DB::transaction(function () use ($telegramId, $chatId, $pesanMasukId, $conflictCaseId, $candidateCode, $parseResultId): PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $this->supersede($telegramId);

            $now = CarbonImmutable::now('UTC');
            $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
            $id = (int) DB::table('pending_confirmations')->insertGetId([
                'telegram_id' => $telegramId,
                'chat_id' => $chatId,
                'bot_message_id' => 0,
                'pesan_masuk_id' => $pesanMasukId,
                'parse_result_id' => $parseResultId,
                'payload' => '{}',
                'state' => ConfirmationState::Menunggu->value,
                'expires_at' => $now->addHours($expireHours),
                'created_at' => $now,
                'closed_at' => null,
            ]);

            $code = is_string($candidateCode) && trim($candidateCode) !== '' ? trim($candidateCode) : null;
            $text = $code !== null
                ? "Pengeluaran mirip sudah tercatat sebagai {$code}. Ganda?"
                : 'Pengeluaran mirip sudah tercatat. Ganda?';
            $buttons = [[
                [
                    'text' => 'Simpan lagi',
                    'callback_data' => "c:{$id}:pilih:".ConflictOption::K6_BUTTON_SIMPAN,
                ],
                [
                    'text' => 'Abaikan',
                    'callback_data' => "c:{$id}:pilih:".ConflictOption::K6_BUTTON_ABAIKAN,
                ],
            ]];
            $payload = [
                'jenis' => 'k6_ganda',
                'parse_result_id' => $parseResultId,
                'reasons' => ['bentrok'],
                'kind' => 'K6',
                'conflict_case_id' => $conflictCaseId,
                'entry_code' => $code,
                'questions' => [
                    [
                        'field' => 'k6',
                        'text' => $text,
                        'buttons' => array_merge(...$buttons),
                        'priority' => 1,
                    ],
                ],
                'reminded' => false,
                'round' => 1,
            ];

            DB::table('pending_confirmations')
                ->where('id', $id)
                ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

            $this->outbox->enqueue(
                "confirm:{$id}:question",
                $chatId,
                'tombol',
                [
                    'text' => $text."\n\n".self::NOTICE,
                    'buttons' => $buttons,
                ],
                $telegramId,
            );

            return PendingConfirmation::query()->findOrFail($id);
        });
    }

    /**
     * @param  array<string, mixed>  $old
     */
    public function openK1Undo(
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        string $entryType,
        int $entryId,
        array $old,
        ?int $parseResultId,
    ): PendingConfirmation {
        $now = CarbonImmutable::now('UTC');
        $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
        $payload = [
            'jenis' => 'k1_undo',
            'entry_type' => $entryType,
            'entry_id' => $entryId,
            'old' => $old,
            'parse_result_id' => $parseResultId,
            'reminded' => false,
            'round' => 1,
        ];
        $id = (int) DB::table('pending_confirmations')->insertGetId([
            'telegram_id' => $telegramId,
            'chat_id' => $chatId,
            'bot_message_id' => 0,
            'pesan_masuk_id' => $pesanMasukId,
            'parse_result_id' => $parseResultId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'state' => ConfirmationState::Menunggu->value,
            'expires_at' => $now->addHours($expireHours),
            'created_at' => $now,
            'closed_at' => null,
        ]);

        return PendingConfirmation::query()->findOrFail($id);
    }

    public function handleCallback(IncomingMessage $message, ConfirmationCallback $callback): string
    {
        $now = CarbonImmutable::now('UTC');

        $result = DB::transaction(function () use ($message, $callback, $now): string {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $row = DB::table('pending_confirmations')
                ->where('id', $callback->confirmationId)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return self::RESULT_STALE;
            }

            if ((int) $row->telegram_id !== (int) $message->telegram_id) {
                return self::RESULT_FORBIDDEN;
            }

            if ($row->state !== ConfirmationState::Menunggu->value) {
                return self::RESULT_STALE;
            }

            if ($now->greaterThanOrEqualTo(CarbonImmutable::parse((string) $row->expires_at, 'UTC')->setTimezone('UTC'))) {
                $this->expireRow($row, $now);

                return self::RESULT_STALE;
            }

            $payload = $this->decodePayload($row->payload);

            if (isset($payload['parse_result_id']) && (int) $payload['parse_result_id'] !== (int) $row->parse_result_id) {
                return self::RESULT_STALE;
            }

            $action = strtolower($callback->action);
            $option = $callback->option !== null ? strtolower($callback->option) : null;

            if (($payload['jenis'] ?? null) === 'replay') {
                return $this->handleReplayCallback($row, $payload, $action, $option, $message, $now);
            }

            if (($payload['jenis'] ?? null) === 'k1_undo'
                && ($action === 'batal' || ($action === 'pilih' && $option === 'batal'))) {
                if (! $this->restoreK1Undo($payload, (int) $message->telegram_id)) {
                    return self::RESULT_STALE;
                }

                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);
                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary(
                    $row,
                    ['reply' => ['text' => 'Perubahan dibatalkan. Nilai lama dikembalikan.', 'buttons' => []]],
                    self::RESULT_APPROVED,
                    $effectiveMessageId,
                );

                return self::RESULT_ANSWERED;
            }

            if (in_array($action, ['batal', 'tolak', 'tidak'], true)
                || ($action === 'pilih' && in_array($option, ['batal', 'tolak', 'tidak'], true))) {
                $this->closeRow($row, ConfirmationState::Ditolak, $now);
                $this->enqueueEditSummary($row, null, self::RESULT_REJECTED, (int) ($message->message_id ?? 0));

                return self::RESULT_REJECTED;
            }

            if (($payload['jenis'] ?? null) === 'reminder_response'
                && in_array($action, ['ya', 'setuju', 'simpan'], true)) {
                $replyText = $this->applyReminderResponse($payload, $message);

                if ($replyText === null) {
                    return self::RESULT_STALE;
                }

                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);
                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary(
                    $row,
                    ['reply' => ['text' => $replyText, 'buttons' => []]],
                    self::RESULT_APPROVED,
                    $effectiveMessageId,
                );

                return self::RESULT_APPROVED;
            }

            if (in_array($action, ['ya', 'setuju', 'simpan'], true)
                || ($action === 'pilih' && in_array($option, ['ya', 'benar', 'sesuai', 'tetap'], true))) {
                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);

                if ($this->isLongMessage($payload)) {
                    $this->continueLongMessage($row, $payload, $now, $effectiveMessageId);

                    return self::RESULT_APPROVED;
                }

                if (! $this->canMaterialize($payload, true)) {
                    return self::RESULT_UNSUPPORTED;
                }

                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $materialized = $this->materialize(
                    $payload,
                    (int) $row->telegram_id,
                    $this->approvalStatus($payload),
                    'bot',
                    $row->parse_result_id !== null ? (int) $row->parse_result_id : null,
                    (int) $row->chat_id,
                    (int) $row->pesan_masuk_id,
                );
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary($row, $materialized, self::RESULT_APPROVED, $effectiveMessageId);

                return self::RESULT_APPROVED;
            }

            if ($action === 'ubah') {
                return self::RESULT_EDIT;
            }

            if (isset($payload['conflict_case_id'])
                && $action === 'pilih'
                && in_array($option, ['a', 'b'], true)) {
                $conflictOption = strtoupper((string) $option);
                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);

                if ($conflictOption === 'B' && ($payload['jenis'] ?? null) === 'k7_duplikat') {
                    $case = ConflictCase::query()->find((int) $payload['conflict_case_id']);

                    if (! $case instanceof ConflictCase || $case->resolved_at !== null) {
                        return self::RESULT_STALE;
                    }

                    $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                    $row->bot_message_id = $effectiveMessageId;
                    $code = is_string($payload['entry_code'] ?? null) ? $payload['entry_code'] : null;

                    try {
                        $text = app(ReplayCallbackHandler::class)->startForK7Case($message, $case, $code);
                    } catch (ConflictAlreadyResolvedException) {
                        return self::RESULT_STALE;
                    }

                    $this->enqueueEditSummary(
                        $row,
                        ['reply' => ['text' => $text, 'buttons' => []]],
                        self::RESULT_APPROVED,
                        $effectiveMessageId,
                    );

                    return self::RESULT_ANSWERED;
                }

                try {
                    $this->conflicts->resolve(
                        (int) $payload['conflict_case_id'],
                        $conflictOption,
                        (string) $message->telegram_id,
                    );
                } catch (ConflictAlreadyResolvedException) {
                    return self::RESULT_STALE;
                } catch (\InvalidArgumentException) {
                    return self::RESULT_UNSUPPORTED;
                }

                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $code = $payload['entry_code'] ?? null;
                $text = $conflictOption === 'A'
                    ? (is_string($code) && trim($code) !== '' ? "Sudah tercatat sebagai {$code}" : 'Sudah tercatat')
                    : 'Proses ulang belum tersedia.';
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary(
                    $row,
                    ['reply' => ['text' => $text, 'buttons' => []]],
                    self::RESULT_APPROVED,
                    $effectiveMessageId,
                );

                return self::RESULT_ANSWERED;
            }

            if (isset($payload['conflict_case_id'])
                && ($payload['jenis'] ?? null) === 'k6_ganda'
                && $action === 'pilih'
                && ($conflictOption = ConflictOption::k6ActionFromButton((string) $option)) !== null) {
                try {
                    $resolved = $this->conflicts->resolve(
                        (int) $payload['conflict_case_id'],
                        $conflictOption,
                        (string) $message->telegram_id,
                    );
                } catch (ConflictAlreadyResolvedException) {
                    return self::RESULT_STALE;
                } catch (\InvalidArgumentException) {
                    return self::RESULT_UNSUPPORTED;
                }

                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);
                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $text = $this->k6ResultText($resolved, $conflictOption);
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary(
                    $row,
                    ['reply' => ['text' => $text, 'buttons' => []]],
                    self::RESULT_APPROVED,
                    $effectiveMessageId,
                );

                return self::RESULT_ANSWERED;
            }

            if (isset($payload['conflict_case_id'])
                && $action === 'pilih'
                && ($conflictOption = ConflictOption::k1ActionFromButton((string) $option)) !== null) {
                try {
                    $resolved = $this->conflicts->resolve(
                        (int) $payload['conflict_case_id'],
                        $conflictOption,
                        (string) $message->telegram_id,
                    );
                } catch (ConflictAlreadyResolvedException) {
                    return self::RESULT_STALE;
                } catch (\InvalidArgumentException) {
                    return self::RESULT_UNSUPPORTED;
                }

                $effectiveMessageId = (int) $row->bot_message_id > 0
                    ? (int) $row->bot_message_id
                    : (int) ($message->message_id ?? 0);
                $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
                $text = $this->k1ResultText($resolved, (string) $option);
                $row->bot_message_id = $effectiveMessageId;
                $this->enqueueEditSummary(
                    $row,
                    ['reply' => ['text' => $text, 'buttons' => []]],
                    self::RESULT_APPROVED,
                    $effectiveMessageId,
                );

                return self::RESULT_ANSWERED;
            }

            if ($action === 'pilih') {
                $payload['answers'] = is_array($payload['answers'] ?? null) ? $payload['answers'] : [];
                $payload['answers'][] = [
                    'action' => 'pilih',
                    'option' => $callback->option,
                    'at' => $now->toIso8601String(),
                ];

                DB::table('pending_confirmations')
                    ->where('id', $row->id)
                    ->where('state', ConfirmationState::Menunggu->value)
                    ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

                return self::RESULT_ANSWERED;
            }

            return self::RESULT_STALE;
        });

        $this->answerCallback($message, $result);

        return $result;
    }

    public function handleTextReply(IncomingMessage $message): bool
    {
        $text = $this->normalizeText((string) ($message->raw_text ?? ''));

        if ($text === '') {
            return false;
        }

        $now = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($message, $text, $now): bool {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $waiting = DB::table('pending_confirmations')
                ->where('telegram_id', $message->telegram_id)
                ->where('state', ConfirmationState::Menunggu->value)
                ->orderByDesc('id')
                ->get();

            if ($waiting->isEmpty()) {
                return false;
            }

            $row = null;
            $replyTo = $message->reply_to_message_id !== null ? (int) $message->reply_to_message_id : null;

            if ($replyTo !== null) {
                foreach ($waiting as $candidate) {
                    $botMessageId = (int) $candidate->bot_message_id;

                    if ($botMessageId === $replyTo || $botMessageId === 0) {
                        $row = $candidate;

                        break;
                    }
                }

                if ($row === null) {
                    return false;
                }
            } else {
                if ($waiting->count() !== 1) {
                    return false;
                }

                $row = $waiting->first();
            }

            $locked = DB::table('pending_confirmations')
                ->where('id', $row->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->state !== ConfirmationState::Menunggu->value) {
                return false;
            }

            if ($now->greaterThanOrEqualTo(CarbonImmutable::parse((string) $locked->expires_at, 'UTC')->setTimezone('UTC'))) {
                $this->expireRow($locked, $now);

                return false;
            }

            $isApproval = in_array($text, self::APPROVAL_WORDS, true);
            $isRejection = in_array($text, self::REJECTION_WORDS, true);

            if (! $isApproval && ! $isRejection) {
                $this->remindOnce($locked);

                return false;
            }

            $payload = $this->decodePayload($locked->payload);

            if ($isApproval && ! $this->isLongMessage($payload) && ! $this->canMaterialize($payload, true)) {
                return false;
            }

            $effectiveMessageId = (int) $locked->bot_message_id > 0
                ? (int) $locked->bot_message_id
                : (int) ($replyTo ?? 0);

            if ($isRejection) {
                $this->closeRow($locked, ConfirmationState::Ditolak, $now, $effectiveMessageId);
                $this->enqueueEditSummary($locked, null, self::RESULT_REJECTED, $effectiveMessageId);

                return true;
            }

            if ($this->isLongMessage($payload)) {
                $this->continueLongMessage($locked, $payload, $now, $effectiveMessageId);

                return true;
            }

            $this->closeRow($locked, ConfirmationState::Dijawab, $now, $effectiveMessageId);
            $materialized = $this->materialize(
                $payload,
                (int) $locked->telegram_id,
                $this->approvalStatus($payload),
                'bot',
                $locked->parse_result_id !== null ? (int) $locked->parse_result_id : null,
                (int) $locked->chat_id,
                (int) $locked->pesan_masuk_id,
            );
            $locked->bot_message_id = $effectiveMessageId;
            $this->enqueueEditSummary($locked, $materialized, self::RESULT_APPROVED, $effectiveMessageId);

            return true;
        });
    }

    public function expireDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');

        $ids = DB::table('pending_confirmations')
            ->where('state', ConfirmationState::Menunggu->value)
            ->where('expires_at', '<=', $now->format('Y-m-d H:i:sP'))
            ->orderBy('id')
            ->pluck('id');

        $expired = 0;

        foreach ($ids as $id) {
            $didExpire = DB::transaction(function () use ($id, $now): bool {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                $row = DB::table('pending_confirmations')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if ($row === null || $row->state !== ConfirmationState::Menunggu->value) {
                    return false;
                }

                if (CarbonImmutable::parse((string) $row->expires_at, 'UTC')->setTimezone('UTC')->greaterThan($now)) {
                    return false;
                }

                $this->expireRow($row, $now);

                return true;
            });

            if ($didExpire) {
                $expired++;
            }
        }

        return $expired;
    }

    public function supersede(int $telegramId): ?PendingConfirmation
    {
        return DB::transaction(function () use ($telegramId): ?PendingConfirmation {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $row = DB::table('pending_confirmations')
                ->where('telegram_id', $telegramId)
                ->where('state', ConfirmationState::Menunggu->value)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $now = CarbonImmutable::now('UTC');
            $this->closeRow($row, ConfirmationState::Dipindahkan, $now);
            $payload = $this->decodePayload($row->payload);

            if ($this->canMaterialize($payload)) {
                $this->materialize(
                    $payload,
                    (int) $row->telegram_id,
                    'menunggu_konfirmasi',
                    'system',
                    $row->parse_result_id !== null ? (int) $row->parse_result_id : null,
                );
            }

            $this->outbox->enqueue(
                "confirm:{$row->id}:superseded",
                (int) $row->chat_id,
                'teks',
                ['text' => self::SUPERSEDED_NOTICE],
                (int) $row->telegram_id,
            );

            return PendingConfirmation::query()->find($row->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Decision $decision, ?int $parseResultId, int $confirmationId): array
    {
        $questions = [];

        foreach ($decision->questions as $question) {
            $buttons = [];

            foreach ($question->buttons as $button) {
                $data = preg_replace('/^c:\d+:/', 'c:'.$confirmationId.':', $button['callback_data']);

                if (! is_string($data) || strlen($data) > 64) {
                    $data = 'c:'.$confirmationId.':ya';
                }

                $buttons[] = [
                    'text' => $button['text'],
                    'callback_data' => $data,
                ];
            }

            $questions[] = [
                'field' => $question->field,
                'text' => $question->text,
                'buttons' => $buttons,
                'priority' => $question->priority,
            ];
        }

        return [
            'jenis' => $decision->entryDraft['jenis'] ?? 'entri',
            'entry' => $decision->entryDraft,
            'parse_result_id' => $parseResultId,
            'reasons' => $decision->reasons,
            'questions' => $questions,
            'kind' => $decision->kind,
            'reminded' => false,
            'round' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: list<list<array{text: string, callback_data: string}>>}
     */
    private function questionMessage(Decision $decision, array $payload): array
    {
        $texts = [];
        $buttons = [];

        foreach ($payload['questions'] ?? [] as $question) {
            if (is_array($question) && is_string($question['text'] ?? null) && $question['text'] !== '') {
                $texts[] = $question['text'];
            }

            $questionButtons = is_array($question['buttons'] ?? null) ? $question['buttons'] : [];

            if ($questionButtons !== []) {
                foreach (array_chunk($questionButtons, 2) as $chunk) {
                    $buttons[] = array_values($chunk);
                }
            }
        }

        if ($texts === []) {
            $texts[] = $decision->message ?? 'Konfirmasi entri ini?';
        }

        if ($buttons === []) {
            $id = $payload['questions'][0]['buttons'][0]['callback_data'] ?? null;
            $confirmationId = 0;

            if (is_string($id) && preg_match('/^c:(\d+):/', $id, $match) === 1) {
                $confirmationId = (int) $match[1];
            }

            $buttons = [
                [
                    ['text' => 'Ya, simpan', 'callback_data' => 'c:'.$confirmationId.':ya'],
                    ['text' => 'Batal', 'callback_data' => 'c:'.$confirmationId.':batal'],
                ],
            ];
        }

        return [implode("\n", $texts)."\n\n".self::NOTICE, $buttons];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $raw): array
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
     * @param  array<string, mixed>  $payload
     */
    private function canMaterialize(array $payload, bool $strict = false): bool
    {
        $entry = $payload['entry'] ?? null;

        if (! is_array($entry)) {
            return false;
        }

        $jenis = $entry['jenis'] ?? $payload['jenis'] ?? null;

        if ($jenis === 'pengeluaran') {
            $amount = $entry['amount'] ?? null;

            if (! is_int($amount) || $amount <= 0) {
                return false;
            }

            $category = mb_strtolower(trim((string) ($entry['category'] ?? '')));
            $itemName = trim((string) ($entry['item_name'] ?? $entry['nama_barang'] ?? ''));

            if ($category === 'sparepart' && $itemName === '') {
                return false;
            }

            if ($strict) {
                $reasons = is_array($payload['reasons'] ?? null) ? $payload['reasons'] : [];

                if (in_array('klien_tidak_dikenal', $reasons, true)
                    || in_array('klien_banyak', $reasons, true)) {
                    return false;
                }
            }

            return true;
        }

        if ($jenis !== 'jadwal') {
            return false;
        }

        return is_numeric($entry['client_id'] ?? null) && (int) $entry['client_id'] > 0;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function approvalStatus(array $payload): string
    {
        $entry = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];
        $jenis = $entry['jenis'] ?? $payload['jenis'] ?? null;

        if ($jenis === 'pengeluaran') {
            return ($entry['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';
        }

        $status = $entry['status'] ?? null;

        if (in_array($status, ['terjadwal', 'tentatif'], true)) {
            return $status;
        }

        return (bool) ($entry['tentative'] ?? false) ? 'tentatif' : 'terjadwal';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function materialize(
        array $payload,
        int $telegramId,
        string $status,
        string $source,
        ?int $parseResultId,
        ?int $chatId = null,
        ?int $pesanMasukId = null,
    ): ?array {
        $entry = $payload['entry'] ?? null;

        if (! is_array($entry)) {
            return null;
        }

        $jenis = $entry['jenis'] ?? $payload['jenis'] ?? null;

        if ($jenis === 'pengeluaran') {
            $amount = $entry['amount'] ?? null;

            if (! is_int($amount) || $amount <= 0) {
                return null;
            }

            $actor = $source === 'bot' ? (string) $telegramId : 'system';
            $expense = $this->expenses->createFromBot(
                ExpenseDraft::fromArray($entry),
                $status,
                $source,
                $parseResultId,
                $actor,
            );

            return [
                'jenis' => 'pengeluaran',
                'expense' => $expense,
                'reply' => $this->expenseReplies->format($expense),
            ];
        }

        if ($jenis !== 'jadwal') {
            return null;
        }

        if (! is_numeric($entry['client_id'] ?? null) || (int) $entry['client_id'] <= 0) {
            return null;
        }

        $actor = $source === 'bot' ? (string) $telegramId : 'system';

        try {
            $schedule = $this->schedules->createFromBot(
                EntryDraft::fromArray($entry),
                $status,
                $source,
                $parseResultId,
                $actor,
                (bool) ($payload['conflict_confirmed'] ?? false),
            );
        } catch (ScheduleConflictException $exception) {
            $text = $exception->getMessage().' Jadwal belum disimpan.';
            $buttons = [];

            if ($source === 'bot' && $chatId !== null && $pesanMasukId !== null) {
                $confirmationId = $this->openConflictConfirmation(
                    $payload,
                    $telegramId,
                    $chatId,
                    $pesanMasukId,
                    $parseResultId,
                );

                if ($confirmationId !== null) {
                    $confirmLabel = $exception->mode === 'C' ? 'Tetap simpan' : 'Pertahankan jadwal baru';
                    $text = $exception->getMessage().' Jadwal belum disimpan.';
                    $buttons = [
                        [
                            ['text' => $confirmLabel, 'callback_data' => "c:{$confirmationId}:ya"],
                            ['text' => 'Batalkan', 'callback_data' => "c:{$confirmationId}:batal"],
                        ],
                    ];
                }
            }

            return [
                'jenis' => 'jadwal',
                'schedule' => null,
                'reply' => [
                    'text' => $text,
                    'buttons' => $buttons,
                ],
            ];
        }

        return [
            'jenis' => 'jadwal',
            'schedule' => $schedule,
            'reply' => $this->replies->format($schedule),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function openConflictConfirmation(
        array $payload,
        int $telegramId,
        int $chatId,
        int $pesanMasukId,
        ?int $parseResultId,
    ): ?int {
        $now = CarbonImmutable::now('UTC');
        $expireHours = max(1, (int) Settings::get('confirm.expire_hours'));
        $nextPayload = $payload;
        $nextPayload['conflict_confirmed'] = true;
        unset($nextPayload['questions'], $nextPayload['answers']);

        $id = (int) DB::table('pending_confirmations')->insertGetId([
            'telegram_id' => $telegramId,
            'chat_id' => $chatId,
            'bot_message_id' => 0,
            'pesan_masuk_id' => $pesanMasukId,
            'parse_result_id' => $parseResultId,
            'payload' => '{}',
            'state' => ConfirmationState::Menunggu->value,
            'expires_at' => $now->addHours($expireHours),
            'created_at' => $now,
            'closed_at' => null,
        ]);

        DB::table('pending_confirmations')
            ->where('id', $id)
            ->update(['payload' => json_encode($nextPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyReminderResponse(array $payload, IncomingMessage $message): ?string
    {
        $scheduleId = $payload['schedule_id'] ?? null;
        $action = $payload['aksi'] ?? null;
        $version = $payload['version'] ?? null;

        if (! is_numeric($scheduleId) || ! is_numeric($version) || ! in_array($action, ['sudah', 'batal'], true)) {
            return null;
        }

        $schedule = Schedule::withTrashed()->with('client')->find((int) $scheduleId);

        if (! $schedule instanceof Schedule) {
            return null;
        }

        if ($schedule->trashed() || $schedule->status->value !== 'terjadwal') {
            return null;
        }

        if ((int) $schedule->version !== (int) $version) {
            return null;
        }

        $actor = (string) $message->telegram_id;

        if ($action === 'sudah') {
            try {
                $updated = $this->scheduleService->completeFromBot($schedule, (int) $version, $actor);
            } catch (VersionMismatchException|ValidationException) {
                return null;
            }

            $this->audit->log(
                $actor,
                'reminder_response',
                [
                    'schedule_id' => (int) $updated->id,
                    'aksi' => 'sudah',
                    'version' => (int) $version,
                ],
                'schedule',
                (int) $updated->id,
            );
            $this->audit->log(
                $actor,
                'status_changed',
                [
                    'schedule_id' => (int) $updated->id,
                    'from' => 'terjadwal',
                    'to' => 'selesai',
                    'via' => 'reminder_response',
                ],
                'schedule',
                (int) $updated->id,
            );

            return "Jadwal {$updated->code} ditandai selesai.";
        }

        $reply = $this->cancelEntry->cancel($schedule, $message);
        $fresh = $schedule->fresh();

        $this->audit->log(
            $actor,
            'reminder_response',
            [
                'schedule_id' => (int) $schedule->id,
                'aksi' => 'batal',
                'version' => (int) $version,
                'result' => $fresh?->status->value === 'dibatalkan' ? 'dibatalkan' : 'tidak_berubah',
            ],
            'schedule',
            (int) $schedule->id,
        );

        if ($fresh?->status->value === 'dibatalkan') {
            $this->audit->log(
                $actor,
                'status_changed',
                [
                    'schedule_id' => (int) $schedule->id,
                    'from' => 'terjadwal',
                    'to' => 'dibatalkan',
                    'via' => 'reminder_response',
                ],
                'schedule',
                (int) $schedule->id,
            );
        }

        return (string) ($reply['text'] ?? 'Tidak ada perubahan.');
    }

    private function closeRow(object $row, ConfirmationState $state, CarbonImmutable $now, ?int $botMessageId = null): void
    {
        $changes = [
            'state' => $state->value,
            'closed_at' => $now,
        ];

        if ($botMessageId !== null && (int) $row->bot_message_id === 0 && $botMessageId > 0) {
            $changes['bot_message_id'] = $botMessageId;
        }

        $updated = DB::table('pending_confirmations')
            ->where('id', $row->id)
            ->where('state', ConfirmationState::Menunggu->value)
            ->update($changes);

        if ($updated !== 1) {
            throw new \RuntimeException('Konfirmasi sudah tidak menunggu.');
        }
    }

    private function expireRow(object $row, CarbonImmutable $now): void
    {
        $this->closeRow($row, ConfirmationState::Kedaluwarsa, $now);
        $payload = $this->decodePayload($row->payload);

        if ($this->canMaterialize($payload)) {
            $this->materialize(
                $payload,
                (int) $row->telegram_id,
                'menunggu_konfirmasi',
                'system',
                $row->parse_result_id !== null ? (int) $row->parse_result_id : null,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isLongMessage(array $payload): bool
    {
        $jenis = $payload['jenis'] ?? ($payload['entry']['jenis'] ?? null);

        return $jenis === 'pesan_panjang';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function continueLongMessage(object $row, array $payload, CarbonImmutable $now, int $messageId): void
    {
        $this->closeRow($row, ConfirmationState::Dijawab, $now, $messageId);

        $pesanMasukId = $payload['entry']['pesan_masuk_id'] ?? $row->pesan_masuk_id ?? null;

        if (is_numeric($pesanMasukId) && (int) $pesanMasukId > 0) {
            DB::table('pesan_masuk')
                ->where('id', (int) $pesanMasukId)
                ->update([
                    'status' => 'menunggu',
                    'available_at' => $now,
                    'processed_at' => null,
                    'lease_until' => null,
                    'attempts' => 0,
                    'last_error' => null,
                ]);

            ProcessIncomingMessage::dispatch((int) $pesanMasukId, true)->afterCommit();
        }

        $row->bot_message_id = $messageId;

        $this->outbox->enqueue(
            "confirm:{$row->id}:edit",
            (int) $row->chat_id,
            'edit',
            [
                'message_id' => $messageId,
                'text' => 'Pesan panjang dilanjutkan untuk diproses.',
                'buttons' => [],
            ],
            (int) $row->telegram_id,
        );
    }

    /**
     * @param  array<string, mixed>|null  $materialized
     */
    private function enqueueEditSummary(object $row, ?array $materialized, string $result, int $fallbackMessageId): void
    {
        $messageId = (int) $row->bot_message_id > 0 ? (int) $row->bot_message_id : $fallbackMessageId;

        if ($messageId <= 0) {
            return;
        }

        if ($result === self::RESULT_REJECTED) {
            $text = 'Konfirmasi dibatalkan. Tidak ada entri yang disimpan.';
            $buttons = [];
        } elseif (is_array($materialized['reply'] ?? null)) {
            $text = (string) $materialized['reply']['text'];
            $buttons = $materialized['reply']['buttons'];
        } else {
            $text = 'Konfirmasi diproses.';
            $buttons = [];
        }

        $this->outbox->enqueue(
            "confirm:{$row->id}:edit",
            (int) $row->chat_id,
            'edit',
            [
                'message_id' => $messageId,
                'text' => $text,
                'buttons' => $buttons,
            ],
            (int) $row->telegram_id,
        );
    }

    private function remindOnce(object $row): void
    {
        $payload = $this->decodePayload($row->payload);

        if ((bool) ($payload['reminded'] ?? false)) {
            return;
        }

        $payload['reminded'] = true;

        DB::table('pending_confirmations')
            ->where('id', $row->id)
            ->where('state', ConfirmationState::Menunggu->value)
            ->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        $this->outbox->enqueue(
            "confirm:{$row->id}:remind",
            (int) $row->chat_id,
            'teks',
            ['text' => 'Balas ya untuk menyimpan atau batal untuk membatalkan.'],
            (int) $row->telegram_id,
        );
    }

    private function answerCallback(IncomingMessage $message, string $result): void
    {
        $text = match ($result) {
            self::RESULT_APPROVED => 'Konfirmasi disimpan.',
            self::RESULT_REJECTED => 'Konfirmasi ditolak.',
            self::RESULT_FORBIDDEN => 'Tombol ini bukan milik Anda.',
            self::RESULT_ANSWERED => 'Jawaban diterima.',
            self::RESULT_EDIT => 'Silakan kirim data perubahan atau ubah lewat web.',
            self::RESULT_UNSUPPORTED => 'Fitur ini belum tersedia.',
            default => self::STALE_TEXT,
        };

        $callbackQueryId = is_string($message->callback_query_id) && $message->callback_query_id !== ''
            ? $message->callback_query_id
            : (string) $message->update_id;

        $this->outbox->enqueue(
            "answer:cb:{$message->id}",
            (int) ($message->chat_id ?? 0),
            'answer_callback',
            [
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
                'show_alert' => false,
            ],
            $message->telegram_id,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleReplayCallback(
        object $row,
        array $payload,
        string $action,
        ?string $option,
        IncomingMessage $message,
        CarbonImmutable $now,
    ): string {
        $preview = ReplayPreview::tryFromArray($payload['replay'] ?? null);

        if (! $preview instanceof ReplayPreview
            || $preview->parseResultId !== (int) $row->parse_result_id
            || (int) ($payload['parse_result_id'] ?? 0) !== $preview->parseResultId) {
            return self::RESULT_STALE;
        }

        $effectiveMessageId = (int) $row->bot_message_id > 0
            ? (int) $row->bot_message_id
            : (int) ($message->message_id ?? 0);
        $actor = (string) $message->telegram_id;

        if ($action === 'batal' || ($action === 'pilih' && $option === 'batal')) {
            $this->replay->discard($preview);
            $this->closeRow($row, ConfirmationState::Ditolak, $now, $effectiveMessageId);
            $row->bot_message_id = $effectiveMessageId;
            $this->enqueueEditSummary(
                $row,
                ['reply' => ['text' => 'Proses ulang dibatalkan. Tidak ada perubahan.', 'buttons' => []]],
                self::RESULT_APPROVED,
                $effectiveMessageId,
            );

            return self::RESULT_ANSWERED;
        }

        $createNew = $action === 'pilih' && $option === 'baru';
        $confirm = in_array($action, ['ya', 'setuju', 'simpan'], true)
            || ($action === 'pilih' && in_array($option, ['ya', 'baru'], true));

        if (! $confirm) {
            return self::RESULT_STALE;
        }

        if ($createNew !== $preview->typeChanged) {
            return self::RESULT_STALE;
        }

        try {
            $result = $this->replay->apply($preview, $actor, $createNew);
        } catch (StaleReplayPreviewException|ReplayUnavailableException $exception) {
            $this->closeRow($row, ConfirmationState::Kedaluwarsa, $now, $effectiveMessageId);
            $row->bot_message_id = $effectiveMessageId;
            $this->enqueueEditSummary(
                $row,
                ['reply' => ['text' => $exception->getMessage(), 'buttons' => []]],
                self::RESULT_APPROVED,
                $effectiveMessageId,
            );

            return self::RESULT_STALE;
        }

        $this->closeRow($row, ConfirmationState::Dijawab, $now, $effectiveMessageId);
        $row->bot_message_id = $effectiveMessageId;
        $this->enqueueEditSummary(
            $row,
            ['reply' => ['text' => $this->replayResultText($result), 'buttons' => []]],
            self::RESULT_APPROVED,
            $effectiveMessageId,
        );

        return self::RESULT_APPROVED;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function replayResultText(array $result): string
    {
        $action = (string) ($result['action'] ?? '');
        $label = (string) ($result['entry_type'] ?? '') === 'expense' ? 'Pengeluaran' : 'Jadwal';
        $code = trim((string) ($result['entry_code'] ?? ''));
        $codeSuffix = $code !== '' ? ' '.$code : '';
        $version = (int) ($result['version'] ?? 0);

        return match ($action) {
            'created' => "{$label} baru{$codeSuffix} dibuat.",
            'updated' => "{$label}{$codeSuffix} diperbarui (versi {$version}).",
            'no_change' => 'tidak ada perubahan.',
            default => (string) ($result['message'] ?? 'Proses ulang diproses.'),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function restoreK1Undo(array $payload, int $telegramId): bool
    {
        $entryType = (string) ($payload['entry_type'] ?? '');
        $entryId = (int) ($payload['entry_id'] ?? 0);
        $old = is_array($payload['old'] ?? null) ? $payload['old'] : [];

        if ($entryId <= 0 || $old === []) {
            return false;
        }

        if ($entryType === 'schedule') {
            $entry = Schedule::withTrashed()->find($entryId);

            if (! $entry instanceof Schedule) {
                return false;
            }

            $changes = [];

            foreach ([
                'client_id', 'contact_id', 'job_type', 'starts_at', 'window_end',
                'duration_min', 'time_exact', 'location', 'problem', 'status',
            ] as $key) {
                if (array_key_exists($key, $old)) {
                    $changes[$key] = $old[$key];
                }
            }

            try {
                $this->entries->update($entry, (int) $entry->version, $changes, (string) $telegramId, 'bot');
            } catch (VersionMismatchException) {
                return false;
            }

            return true;
        }

        if ($entryType === 'expense') {
            $entry = Expense::withTrashed()->find($entryId);

            if (! $entry instanceof Expense) {
                return false;
            }

            $changes = [];

            foreach ([
                'category_id', 'client_id', 'schedule_id', 'amount', 'spent_on',
                'item_name', 'supplier', 'notes', 'paid_on', 'status',
            ] as $key) {
                if (array_key_exists($key, $old)) {
                    $changes[$key] = $old[$key];
                }
            }

            try {
                $this->entries->update($entry, (int) $entry->version, $changes, (string) $telegramId, 'bot');
            } catch (VersionMismatchException) {
                return false;
            }

            return true;
        }

        return false;
    }

    private function k1ResultText(ConflictCase $case, string $option): string
    {
        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $label = $case->entry_type->value === 'expense' ? 'Pengeluaran' : 'Jadwal';
        $code = is_string($proposed['result_code'] ?? null) ? trim($proposed['result_code']) : '';
        $action = (string) ($proposed['result_action'] ?? '');

        if ($action === 'ubah' || $option === ConflictOption::K1_BUTTON_UBAH) {
            return $code !== '' ? "{$label} {$code} diperbarui." : "{$label} lama diperbarui.";
        }

        if ($action === 'tambah' || $option === ConflictOption::K1_BUTTON_TAMBAH) {
            return $code !== '' ? "{$label} baru {$code} ditambahkan." : "{$label} baru ditambahkan.";
        }

        return 'Diabaikan.';
    }

    private function k6ResultText(ConflictCase $case, string $option): string
    {
        $proposed = is_array($case->proposed) ? $case->proposed : [];
        $code = is_string($proposed['result_code'] ?? null) ? trim($proposed['result_code']) : '';

        if ($option === ConflictOption::K6_SIMPAN) {
            return $code !== '' ? "Pengeluaran {$code} disimpan." : 'Pengeluaran disimpan.';
        }

        if ($option === ConflictOption::K6_TOLAK) {
            return 'Pengeluaran ditolak otomatis karena kemungkinan ganda.';
        }

        return 'Diabaikan.';
    }

    private function normalizeText(string $text): string
    {
        $normalized = mb_strtolower(trim($text));
        $normalized = rtrim($normalized, ".!? \t\n\r\0\x0B");

        return $normalized;
    }
}

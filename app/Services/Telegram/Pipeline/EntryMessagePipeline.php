<?php

namespace App\Services\Telegram\Pipeline;

use App\Enums\ConflictKind;
use App\Enums\EntryType;
use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Models\ConflictCase;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncomingMessage;
use App\Models\Schedule;
use App\Services\Bot\ExpenseReplyFormatter;
use App\Services\Bot\Handlers\ReplayCallbackHandler;
use App\Services\Bot\ScheduleReplyFormatter;
use App\Services\Conflicts\ConflictCaseService;
use App\Services\Conflicts\ConflictOption;
use App\Services\Conflicts\Detection\DuplicatePasteDetector;
use App\Services\Conflicts\Detection\DuplicatePasteMatch;
use App\Services\Conflicts\Detection\SimilarityDetector as K1SimilarityDetector;
use App\Services\Expenses\ExpenseDraft;
use App\Services\Expenses\ExpenseWriter;
use App\Services\Messaging\Outbox;
use App\Services\Parser\Ai\AiInvalidOutputException;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Decision\ConflictDetection;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\DecisionEngine;
use App\Services\Parser\Decision\EntryDraft;
use App\Services\Parser\Decision\ParsedEntry;
use App\Services\Parser\Decision\Question;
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
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class EntryMessagePipeline implements MessagePipeline
{
    public function __construct(
        private readonly ConversationHeaderParser $headers,
        private readonly Masker $masker,
        private readonly AiParser $ai,
        private readonly DecisionEngine $engine,
        private readonly Outbox $outbox,
        private readonly ScheduleWriter $schedules,
        private readonly ScheduleReplyFormatter $scheduleReplies,
        private readonly ExpenseWriter $expenses,
        private readonly ExpenseReplyFormatter $expenseReplies,
        private readonly ConfirmationService $confirmations,
        private readonly DuplicatePasteDetector $duplicates,
        private readonly ConflictCaseService $conflicts,
        private readonly K1SimilarityDetector $similarity,
    ) {}

    public function process(IncomingMessage $message): void
    {
        $rawText = (string) ($message->raw_text ?? '');

        if (trim($rawText) === '') {
            return;
        }

        if ($this->handleDuplicatePaste($message)) {
            return;
        }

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
        $parseResultId = $this->storeParseResult($message, $result->entries, $masked->auditText, $result->confidence);

        $this->applyDecision($message, $decision, $parseResultId);
    }

    private function handleDuplicatePaste(IncomingMessage $message): bool
    {
        $match = $this->duplicates->detect($message);

        if (! $match instanceof DuplicatePasteMatch) {
            return false;
        }

        $option = strtoupper((string) Settings::get('conflict.K7'));

        if (! in_array($option, ['A', 'B', 'C'], true)) {
            $option = 'A';
        }

        $hasEntry = $match->entryType !== null && $match->entryId !== null;
        $entryType = $hasEntry ? $match->entryType : EntryType::Message->value;
        $entryId = $hasEntry ? $match->entryId : $match->messageId;
        $proposed = [
            'duplicate_message_id' => $match->messageId,
            'duplicate_update_id' => $match->updateId,
            'entry_type' => $match->entryType,
            'entry_id' => $match->entryId,
            'entry_code' => $match->entryCode,
            'option' => $option,
        ];
        $actor = (string) $message->telegram_id;
        $code = $match->entryCode !== null && trim($match->entryCode) !== ''
            ? trim($match->entryCode)
            : null;

        if ($option === 'C') {
            $case = $this->conflicts->open(
                ConflictKind::K7,
                $entryType,
                $entryId,
                $proposed,
                null,
                $actor,
            );

            $this->confirmations->openDuplicatePasteQuestion(
                (int) $message->telegram_id,
                (int) ($message->chat_id ?? $message->telegram_id),
                (int) $message->id,
                (int) $case->id,
                $code,
            );

            return true;
        }

        $case = $this->conflicts->open(
            ConflictKind::K7,
            $entryType,
            $entryId,
            $proposed,
            null,
            $actor,
        );

        if ($option === 'B') {
            try {
                $text = app(ReplayCallbackHandler::class)->startForK7Case($message, $case, $code);
            } catch (ConflictAlreadyResolvedException) {
                $text = $code !== null ? "Sudah tercatat sebagai {$code}" : 'Sudah tercatat';
            }

            $fresh = $case->fresh();
            $action = $fresh instanceof ConflictCase && is_array($fresh->proposed)
                ? ($fresh->proposed['result_action'] ?? null)
                : null;

            if ($action !== 'pratinjau') {
                $this->reply($message, ['text' => $text, 'buttons' => []]);
            }

            return true;
        }

        $this->conflicts->resolve((int) $case->id, 'A', 'system');
        $text = $code !== null ? "Sudah tercatat sebagai {$code}" : 'Sudah tercatat';
        $this->reply($message, ['text' => $text, 'buttons' => []]);

        return true;
    }

    private function applyDecision(IncomingMessage $message, Decision $decision, int $parseResultId): void
    {
        if ($decision->outcome === Decision::OUTCOME_SIMPAN_LANGSUNG) {
            $this->saveDirect($message, $decision, $parseResultId);

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_TANYA && $decision->kind === ConflictKind::K1->value
            && $decision->conflict instanceof ConflictDetection) {
            $this->handleK1($message, $decision, $parseResultId);

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_TANYA && $decision->kind === ConflictKind::K2->value
            && $decision->conflict instanceof ConflictDetection) {
            $this->handleK2($message, $decision, $parseResultId);

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_TANYA && $decision->kind === ConflictKind::K6->value
            && $decision->conflict instanceof ConflictDetection) {
            $this->handleK6($message, $decision, $parseResultId);

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_TANYA) {
            $this->confirmations->open(
                (int) $message->telegram_id,
                (int) ($message->chat_id ?? $message->telegram_id),
                (int) $message->id,
                $parseResultId,
                $decision,
            );

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_BELUM_SEPAKAT) {
            $draft = is_array($decision->entryDraft) ? $decision->entryDraft : null;

            if ($draft !== null
                && ($draft['jenis'] ?? null) === 'jadwal'
                && is_numeric($draft['client_id'] ?? null)
                && (int) $draft['client_id'] > 0) {
                $this->saveDirect($message, new Decision(Decision::OUTCOME_SIMPAN_LANGSUNG, $draft, [], []), $parseResultId, 'belum_sepakat');

                return;
            }

            $this->reply($message, [
                'text' => $decision->message ?? 'Percakapan belum sepakat; tidak ada entri yang disimpan.',
                'buttons' => [],
            ]);

            return;
        }

        if ($decision->outcome === Decision::OUTCOME_TIDAK_ADA) {
            $this->reply($message, [
                'text' => $decision->message ?? 'tidak ada jadwal atau pengeluaran yang terdeteksi',
                'buttons' => [],
            ]);
        }
    }

    private function handleK1(IncomingMessage $message, Decision $decision, int $parseResultId): void
    {
        $conflict = $decision->conflict;
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];
        $entryType = $conflict?->entryType ?? (($draft['jenis'] ?? null) === 'pengeluaran'
            ? EntryType::Expense->value
            : EntryType::Schedule->value);
        $candidateId = (int) ($conflict?->candidateId ?? 0);
        $proposed = $conflict !== null ? $conflict->proposed : [];
        $proposed['new'] = $draft;
        $proposed['jenis'] = $proposed['jenis'] ?? ($draft['jenis'] ?? null);
        $proposed['entry_type'] = $proposed['entry_type'] ?? $entryType;
        $proposed['candidate_id'] = $proposed['candidate_id'] ?? $candidateId;
        $telegramId = (int) $message->telegram_id;
        $chatId = (int) ($message->chat_id ?? $message->telegram_id);
        $actor = (string) $telegramId;
        $option = strtoupper((string) Settings::get('conflict.K1'));

        if (! in_array($option, ['A', 'B', 'C'], true)) {
            $option = 'A';
        }

        if ($option === 'A') {
            $case = $this->conflicts->open(
                ConflictKind::K1,
                $entryType,
                $candidateId > 0 ? $candidateId : null,
                $proposed,
                $parseResultId,
                $actor,
            );
            $code = is_string($proposed['candidate_code'] ?? null) ? $proposed['candidate_code'] : null;
            $this->confirmations->openK1Question(
                $telegramId,
                $chatId,
                (int) $message->id,
                (int) $case->id,
                $draft,
                $code,
                $parseResultId,
            );

            return;
        }

        if ($option === 'B') {
            $case = $this->conflicts->open(
                ConflictKind::K1,
                $entryType,
                $candidateId > 0 ? $candidateId : null,
                $proposed,
                $parseResultId,
                $actor,
            );
            $resolved = $this->conflicts->resolve((int) $case->id, ConflictOption::K1_UBAH, $actor);
            $resolvedProposed = is_array($resolved->proposed) ? $resolved->proposed : [];
            $old = is_array($resolvedProposed['old'] ?? null) ? $resolvedProposed['old'] : [];
            $undo = $this->confirmations->openK1Undo(
                $telegramId,
                $chatId,
                (int) $message->id,
                $entryType,
                $candidateId,
                $old,
                $parseResultId,
            );

            if ($entryType === EntryType::Schedule->value) {
                $schedule = Schedule::query()->find($candidateId);
                $reply = $schedule instanceof Schedule
                    ? $this->scheduleReplies->format($schedule)
                    : ['text' => 'Jadwal lama diperbarui.', 'buttons' => []];
            } else {
                $expense = Expense::query()->find($candidateId);
                $reply = $expense instanceof Expense
                    ? $this->expenseReplies->format($expense)
                    : ['text' => 'Pengeluaran lama diperbarui.', 'buttons' => []];
            }

            $reply['text'] = trim((string) $reply['text']).' Tekan Batalkan untuk mengembalikan nilai lama.';
            $reply['buttons'] = [[
                ['text' => 'Batalkan', 'callback_data' => "c:{$undo->id}:batal"],
            ]];
            $this->reply($message, $reply);

            return;
        }

        $status = 'menunggu_konfirmasi';

        if (($draft['jenis'] ?? null) === 'pengeluaran') {
            $created = $this->expenses->createFromBot(
                ExpenseDraft::fromArray($draft),
                $status,
                'bot',
                $parseResultId,
                $actor,
            );
            $savedType = EntryType::Expense->value;
            $reply = $this->expenseReplies->format($created);
        } else {
            $created = $this->schedules->createFromBot(
                EntryDraft::fromArray($draft),
                $status,
                'bot',
                $parseResultId,
                $actor,
            );
            $savedType = EntryType::Schedule->value;
            $reply = $this->scheduleReplies->format($created);
        }

        $proposed['saved_new_entry_id'] = (int) $created->getKey();
        $proposed['result_entry_id'] = (int) $created->getKey();
        $proposed['result_code'] = (string) $created->getAttribute('code');
        $this->conflicts->open(
            ConflictKind::K1,
            $savedType,
            (int) $created->getKey(),
            $proposed,
            $parseResultId,
            $actor,
        );

        $this->reply($message, $reply);
    }

    private function handleK6(IncomingMessage $message, Decision $decision, int $parseResultId): void
    {
        $conflict = $decision->conflict;
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];
        $candidateId = (int) ($conflict?->candidateId ?? 0);
        $proposed = $conflict !== null ? $conflict->proposed : [];
        $proposed['new'] = $draft;
        $proposed['jenis'] = $proposed['jenis'] ?? ($draft['jenis'] ?? 'pengeluaran');
        $proposed['entry_type'] = $proposed['entry_type'] ?? EntryType::Expense->value;
        $proposed['candidate_id'] = $proposed['candidate_id'] ?? $candidateId;
        $telegramId = (int) $message->telegram_id;
        $chatId = (int) ($message->chat_id ?? $message->telegram_id);
        $actor = (string) $telegramId;
        $option = strtoupper((string) Settings::get('conflict.K6'));

        if (! in_array($option, ['A', 'B', 'C'], true)) {
            $option = 'A';
        }

        if ($option === 'A') {
            $case = $this->conflicts->open(
                ConflictKind::K6,
                EntryType::Expense,
                $candidateId > 0 ? $candidateId : null,
                $proposed,
                $parseResultId,
                $actor,
            );
            $code = is_string($proposed['candidate_code'] ?? null) ? $proposed['candidate_code'] : null;
            $this->confirmations->openK6Question(
                $telegramId,
                $chatId,
                (int) $message->id,
                (int) $case->id,
                $code,
                $parseResultId,
            );

            return;
        }

        if ($option === 'C') {
            $case = $this->conflicts->open(
                ConflictKind::K6,
                EntryType::Expense,
                $candidateId > 0 ? $candidateId : null,
                $proposed,
                $parseResultId,
                $actor,
            );
            $this->conflicts->resolve((int) $case->id, ConflictOption::K6_TOLAK, $actor);
            $this->reply($message, [
                'text' => 'Pengeluaran ditolak otomatis karena kemungkinan ganda.',
                'buttons' => [],
            ]);

            return;
        }

        $status = ($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar';

        try {
            $expense = $this->expenses->createFromBot(
                ExpenseDraft::fromArray($draft),
                $status,
                'bot',
                $parseResultId,
                $actor,
            );
        } catch (InvalidArgumentException $exception) {
            throw new PermanentProcessingException('pengeluaran_tidak_valid', $exception);
        }

        $proposed['saved_new_entry_id'] = (int) $expense->getKey();
        $proposed['result_entry_id'] = (int) $expense->getKey();
        $proposed['result_code'] = (string) $expense->getAttribute('code');
        $this->conflicts->open(
            ConflictKind::K6,
            EntryType::Expense,
            (int) $expense->getKey(),
            $proposed,
            $parseResultId,
            $actor,
        );

        $reply = $this->expenseReplies->format($expense);
        $reply['text'] = trim((string) $reply['text']).' Ditandai kemungkinan ganda untuk ditinjau admin.';
        $this->reply($message, $reply);
    }

    private function handleK2(IncomingMessage $message, Decision $decision, int $parseResultId): void
    {
        $conflict = $decision->conflict;
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];
        $entryType = $conflict?->entryType ?? (($draft['jenis'] ?? null) === 'pengeluaran'
            ? EntryType::Expense->value
            : EntryType::Schedule->value);
        $candidateId = (int) ($conflict?->candidateId ?? 0);
        $proposed = $conflict !== null ? $conflict->proposed : [];
        $proposed['new'] = $draft;
        $proposed['jenis'] = $proposed['jenis'] ?? ($draft['jenis'] ?? null);
        $proposed['entry_type'] = $proposed['entry_type'] ?? $entryType;
        $proposed['candidate_id'] = $proposed['candidate_id'] ?? $candidateId;
        $proposed['redirected_from'] = ConflictKind::K1->value;

        $this->conflicts->open(
            ConflictKind::K2,
            $entryType,
            $candidateId > 0 ? $candidateId : null,
            $proposed,
            $parseResultId,
            (string) $message->telegram_id,
        );

        $this->reply($message, [
            'text' => 'Entri lama sudah diedit admin. Kasus K2 dibuka untuk ditinjau tanpa menimpa entri lama.',
            'buttons' => [],
        ]);
    }

    private function saveDirect(
        IncomingMessage $message,
        Decision $decision,
        int $parseResultId,
        ?string $forcedStatus = null,
    ): void {
        $draft = is_array($decision->entryDraft) ? $decision->entryDraft : [];
        $jenis = $draft['jenis'] ?? null;
        $actor = (string) $message->telegram_id;

        if ($jenis === 'pengeluaran') {
            $status = $forcedStatus ?? (($draft['payment_status'] ?? null) === 'belum' ? 'belum_dibayar' : 'sudah_dibayar');

            try {
                $expense = $this->expenses->createFromBot(
                    ExpenseDraft::fromArray($draft),
                    $status,
                    'bot',
                    $parseResultId,
                    $actor,
                );
            } catch (InvalidArgumentException $exception) {
                throw new PermanentProcessingException('pengeluaran_tidak_valid', $exception);
            }

            $this->reply($message, $this->expenseReplies->format($expense));

            return;
        }

        if ($jenis !== 'jadwal') {
            return;
        }

        $status = $forcedStatus ?? (is_string($draft['status'] ?? null) ? $draft['status'] : 'terjadwal');

        try {
            $schedule = $this->schedules->createFromBot(
                EntryDraft::fromArray($draft),
                $status,
                'bot',
                $parseResultId,
                $actor,
            );
        } catch (ScheduleConflictException $exception) {
            $question = new Question(
                'jadwal',
                $exception->getMessage().' Jadwal belum disimpan.',
                [
                    ['text' => 'Ya, simpan', 'callback_data' => 'c:0:ya'],
                    ['text' => 'Batal', 'callback_data' => 'c:0:batal'],
                ],
                2,
            );

            $this->confirmations->open(
                (int) $message->telegram_id,
                (int) ($message->chat_id ?? $message->telegram_id),
                (int) $message->id,
                $parseResultId,
                new Decision(Decision::OUTCOME_TANYA, $draft, [$question], ['bentrok']),
            );

            return;
        } catch (InvalidArgumentException $exception) {
            throw new PermanentProcessingException('jadwal_tidak_valid', $exception);
        }

        $this->reply($message, $this->scheduleReplies->format($schedule));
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

    /**
     * @param  array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}  $reply
     */
    private function reply(IncomingMessage $message, array $reply): void
    {
        $buttons = is_array($reply['buttons'] ?? null) ? $reply['buttons'] : [];
        $kind = $buttons !== [] ? 'tombol' : 'teks';
        $payload = ['text' => (string) $reply['text']];

        if ($buttons !== []) {
            $payload['buttons'] = $buttons;
        }

        $this->outbox->enqueue(
            "entry:{$message->update_id}:reply",
            (int) ($message->chat_id ?? $message->telegram_id),
            $kind,
            $payload,
            (int) $message->telegram_id,
        );
    }
}

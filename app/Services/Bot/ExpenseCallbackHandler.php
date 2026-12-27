<?php

namespace App\Services\Bot;

use App\Enums\EntryType;
use App\Models\Expense;
use App\Models\IncomingMessage;
use App\Services\Audit\EntryWriter;
use App\Services\Audit\VersionMismatchException;
use App\Services\Bot\Handlers\ReplayCallbackHandler;
use App\Services\Messaging\Outbox;
use App\Services\Telegram\ConfirmationService;
use App\Services\Telegram\ExpenseCallback;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ExpenseCallbackHandler
{
    public function __construct(
        private readonly EntryWriter $entries,
        private readonly Outbox $outbox,
        private readonly ReplayCallbackHandler $replayCallbacks,
    ) {}

    public function handle(IncomingMessage $message, ExpenseCallback $callback): string
    {
        $expense = Expense::withTrashed()
            ->with(['client', 'category', 'schedule'])
            ->find($callback->expenseId);

        if (! $expense instanceof Expense) {
            return ConfirmationService::STALE_TEXT;
        }

        if (! $this->ownedBySender($message, $expense)) {
            return ConfirmationService::STALE_TEXT;
        }

        if ($expense->trashed()) {
            return ConfirmationService::STALE_TEXT;
        }

        if ((int) $callback->version !== (int) $expense->version) {
            return ConfirmationService::STALE_TEXT;
        }

        return match ($callback->action) {
            'replay' => $this->replayCallbacks->handle($message, EntryType::Expense, (int) $expense->id, (string) $expense->code),
            'ubah' => $this->askEdit($message, $expense),
            'batal' => $this->cancel($message, $expense),
            default => ConfirmationService::STALE_TEXT,
        };
    }

    private function ownedBySender(IncomingMessage $message, Expense $expense): bool
    {
        if ($message->chat_id === null || $message->message_id === null) {
            return true;
        }

        $row = DB::table('outbound_messages')
            ->where('telegram_message_id', $message->message_id)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            $candidates = DB::table('outbound_messages')
                ->whereIn('kind', ['tombol', 'edit'])
                ->orderByDesc('id')
                ->get();

            foreach ($candidates as $candidate) {
                $payload = json_decode((string) $candidate->payload, true);

                if (is_array($payload)
                    && is_string($payload['text'] ?? null)
                    && $this->containsCode($payload['text'], (string) $expense->code)) {
                    $row = $candidate;

                    break;
                }
            }
        }

        if ($row === null) {
            return true;
        }

        if ((int) $row->chat_id !== (int) $message->chat_id) {
            return false;
        }

        if ($row->telegram_id === null) {
            return true;
        }

        if ((int) $row->telegram_id !== (int) $message->telegram_id) {
            return false;
        }

        $payload = json_decode((string) $row->payload, true);

        if (is_array($payload) && is_string($payload['text'] ?? null)) {
            return $this->containsCode($payload['text'], (string) $expense->code);
        }

        return true;
    }

    private function containsCode(string $text, string $code): bool
    {
        return preg_match('/\b'.preg_quote($code, '/').'\b/u', $text) === 1;
    }

    private function askEdit(IncomingMessage $message, Expense $expense): string
    {
        $this->outbox->enqueue(
            "cb:ubah:{$message->id}",
            (int) ($message->chat_id ?? $message->telegram_id),
            'teks',
            [
                'text' => "Sebutkan perubahan untuk pengeluaran {$expense->code}, misalnya: ubah {$expense->code} nominal 300rb. Untuk banyak field, ubah lewat web.",
            ],
            (int) $message->telegram_id,
        );

        return 'Silakan sebutkan perubahan.';
    }

    private function cancel(IncomingMessage $message, Expense $expense): string
    {
        try {
            $this->entries->update(
                $expense,
                (int) $expense->version,
                [
                    'deleted_at' => CarbonImmutable::now('UTC'),
                ],
                (string) $message->telegram_id,
                'bot',
            );
        } catch (VersionMismatchException) {
            return ConfirmationService::STALE_TEXT;
        }

        $this->editSummary($message, "Pengeluaran {$expense->code} dibatalkan.");

        return 'Pengeluaran dibatalkan.';
    }

    private function editSummary(IncomingMessage $message, string $text): void
    {
        if ($message->message_id === null || $message->chat_id === null) {
            return;
        }

        $this->outbox->enqueue(
            "cb:edit:{$message->id}",
            (int) $message->chat_id,
            'edit',
            [
                'message_id' => (int) $message->message_id,
                'text' => $text,
                'buttons' => [],
            ],
            (int) $message->telegram_id,
        );
    }
}

<?php

namespace App\Services\Telegram\Guards;

use App\Models\IncomingMessage;
use App\Services\Parser\Decision\Decision;
use App\Services\Parser\Decision\Question;
use App\Services\Settings\Settings;
use App\Services\Telegram\ConfirmationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class LongMessageGuard
{
    public const WARNING = 'Pesan panjang, mungkin terpotong. Lanjutkan memproses pesan ini?';

    public function __construct(
        private readonly ConfirmationService $confirmations,
    ) {}

    public function threshold(): int
    {
        return max(1, (int) Settings::get('message.long_threshold'));
    }

    public function shouldHandle(IncomingMessage $message, bool $allowLong): bool
    {
        if ($allowLong || $message->update_type !== 'message' || $message->update_kind !== 'text') {
            return false;
        }

        $text = $message->raw_text;

        return is_string($text) && strlen($text) > $this->threshold();
    }

    public function handle(IncomingMessage $message): void
    {
        DB::transaction(function () use ($message): void {
            $decision = new Decision(
                Decision::OUTCOME_TANYA,
                [
                    'jenis' => 'pesan_panjang',
                    'pesan_masuk_id' => $message->id,
                ],
                [
                    new Question('panjang', self::WARNING, [
                        ['text' => 'Lanjutkan', 'callback_data' => 'c:0:ya'],
                        ['text' => 'Batal', 'callback_data' => 'c:0:batal'],
                    ], 1),
                ],
                ['pesan_panjang'],
            );

            $this->confirmations->open(
                (int) $message->telegram_id,
                (int) ($message->chat_id ?? $message->telegram_id),
                (int) $message->id,
                null,
                $decision,
            );

            DB::table('pesan_masuk')
                ->where('id', $message->id)
                ->update([
                    'status' => 'selesai',
                    'processed_at' => CarbonImmutable::now('UTC'),
                    'lease_until' => null,
                    'last_error' => null,
                ]);
        });
    }
}

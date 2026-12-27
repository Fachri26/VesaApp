<?php

namespace App\Services\Reminders;

use App\Models\TelegramUser;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReminderDispatcher
{
    public function __construct(
        private readonly MorningReminderBuilder $builder,
        private readonly ReminderSender $sender,
    ) {}

    public function dispatch(): void
    {
        if (! Settings::get('reminder.morning_enabled')) {
            return;
        }

        $now = Wib::now();
        $date = $now->toDateString();
        $sendAt = $this->sendTime($date);

        if ($now->lt($sendAt)) {
            return;
        }

        $windowSeconds = (int) Settings::get('reminder.catchup_window_hours') * 3600;
        $lateSeconds = $now->getTimestamp() - $sendAt->getTimestamp();

        if ($now->gt($sendAt) && $lateSeconds >= $windowSeconds) {
            $this->claimSkipped($date, $now);

            return;
        }

        $recipient = TelegramUser::query()
            ->whereNull('revoked_at')
            ->whereNotNull('started_at')
            ->orderBy('telegram_id')
            ->first();

        if ($recipient === null) {
            return;
        }

        $claimed = DB::table('pengingat_log')->insertOrIgnore([
            'schedule_id' => null,
            'kind' => 'pagi',
            'date' => $date,
            'sent_at' => $now->utc(),
            'failed_at' => null,
            'skipped_at' => null,
        ]);

        if ($claimed !== 1) {
            return;
        }

        $text = $this->builder->build($now);

        if ($text === null) {
            if (! Settings::get('reminder.morning_empty_message')) {
                return;
            }

            $text = MorningReminderBuilder::EMPTY_MESSAGE;
        }

        try {
            $this->sender->send((int) $recipient->telegram_id, $text, $date);
        } catch (Throwable) {
            $this->sender->markFailed($date);
        }
    }

    private function sendTime(string $date): CarbonImmutable
    {
        $time = (string) Settings::get('reminder.morning_time');
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return CarbonImmutable::create(
            (int) substr($date, 0, 4),
            (int) substr($date, 5, 2),
            (int) substr($date, 8, 2),
            $hour,
            $minute,
            0,
            Wib::TIMEZONE,
        );
    }

    private function claimSkipped(string $date, CarbonImmutable $now): void
    {
        DB::table('pengingat_log')->insertOrIgnore([
            'schedule_id' => null,
            'kind' => 'pagi',
            'date' => $date,
            'sent_at' => null,
            'failed_at' => null,
            'skipped_at' => $now->utc(),
        ]);
    }
}

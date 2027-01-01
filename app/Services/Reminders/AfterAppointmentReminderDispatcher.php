<?php

namespace App\Services\Reminders;

use App\Enums\ReminderKind;
use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Models\TelegramUser;
use App\Services\Settings\Settings;
use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AfterAppointmentReminderDispatcher
{
    public function __construct(
        private readonly AfterAppointmentReminderBuilder $builder,
        private readonly ReminderSender $sender,
    ) {}

    public function dispatchDue(): DispatchSummary
    {
        $now = Wib::now()->utc();
        $windowSeconds = (int) Settings::get('reminder.catchup_window_hours') * 3600;

        $schedules = Schedule::query()
            ->with('client')
            ->whereNull('deleted_at')
            ->where('status', ScheduleStatus::Terjadwal->value)
            ->where('time_exact', true)
            ->where('reminder_enabled', true)
            ->whereNotNull('starts_at')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($schedules as $schedule) {
            $startsAt = CarbonImmutable::instance($schedule->starts_at)->utc();
            $dueAt = $startsAt->addMinutes(30);

            if ($now->lt($dueAt)) {
                continue;
            }

            $date = Wib::fromUtc($schedule->starts_at)->toDateString();
            $lateSeconds = $now->getTimestamp() - $dueAt->getTimestamp();

            if ($lateSeconds >= $windowSeconds) {
                $inserted = DB::table('pengingat_log')->insertOrIgnore([
                    'schedule_id' => $schedule->id,
                    'kind' => ReminderKind::Susulan30->value,
                    'date' => $date,
                    'sent_at' => null,
                    'failed_at' => null,
                    'skipped_at' => $now,
                ]);

                if ($inserted === 1) {
                    $skipped++;
                }

                continue;
            }

            $claimed = DB::table('pengingat_log')->insertOrIgnore([
                'schedule_id' => $schedule->id,
                'kind' => ReminderKind::Susulan30->value,
                'date' => $date,
                'sent_at' => $now,
                'failed_at' => null,
                'skipped_at' => null,
            ]);

            if ($claimed !== 1) {
                continue;
            }

            $recipients = TelegramUser::query()
                ->whereNull('revoked_at')
                ->whereNotNull('started_at')
                ->orderBy('telegram_id')
                ->get();

            if ($recipients->isEmpty()) {
                $this->sender->markAfterAppointmentFailed((int) $schedule->id, $date);
                $failed++;

                continue;
            }

            $message = $this->builder->build($schedule);
            $deliveryFailed = false;

            foreach ($recipients as $recipient) {
                try {
                    $this->sender->sendAfterAppointment(
                        (int) $schedule->id,
                        $date,
                        (int) $recipient->telegram_id,
                        $message['text'],
                        $message['buttons'],
                    );
                } catch (Throwable) {
                    $deliveryFailed = true;
                }
            }

            if ($deliveryFailed) {
                $this->sender->markAfterAppointmentFailed((int) $schedule->id, $date);
                $failed++;
            } else {
                $sent++;
            }
        }

        return new DispatchSummary($sent, $skipped, $failed);
    }
}

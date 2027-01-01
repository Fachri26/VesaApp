<?php

namespace App\Console\Commands;

use App\Services\Reminders\AfterAppointmentReminderDispatcher;
use App\Services\Reminders\ReminderDispatcher;
use Illuminate\Console\Command;

class DispatchRemindersCommand extends Command
{
    protected $signature = 'reminders:dispatch';

    protected $description = 'Mengirim pengingat pagi dan pengingat 30 menit setelah jadwal.';

    public function handle(ReminderDispatcher $dispatcher, AfterAppointmentReminderDispatcher $afterAppointment): int
    {
        $dispatcher->dispatch();
        $afterAppointment->dispatchDue();

        return self::SUCCESS;
    }
}

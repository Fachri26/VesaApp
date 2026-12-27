<?php

namespace App\Console\Commands;

use App\Services\Reminders\ReminderDispatcher;
use Illuminate\Console\Command;

class DispatchRemindersCommand extends Command
{
    protected $signature = 'reminders:dispatch';

    protected $description = 'Mengirim pengingat pagi jadwal hari ini.';

    public function handle(ReminderDispatcher $dispatcher): int
    {
        $dispatcher->dispatch();

        return self::SUCCESS;
    }
}

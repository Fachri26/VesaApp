<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;
use App\Support\Wib;

final class TomorrowScheduleHandler extends TodayScheduleHandler
{
    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function handle(IncomingMessage $message): array
    {
        return $this->render(Wib::today()->addDay(), 'besok');
    }
}

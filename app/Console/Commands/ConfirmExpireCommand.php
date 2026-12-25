<?php

namespace App\Console\Commands;

use App\Services\Telegram\ConfirmationService;
use Illuminate\Console\Command;

class ConfirmExpireCommand extends Command
{
    protected $signature = 'confirm:expire';

    protected $description = 'Kedaluwarsakan konfirmasi bot yang melewati batas waktu dan materialisasi entrinya ke web.';

    public function handle(ConfirmationService $confirmations): int
    {
        $count = $confirmations->expireDue();

        $this->info("confirm:expire memproses {$count} konfirmasi kedaluwarsa.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\TelegramUser;
use Illuminate\Console\Command;

class TelegramUsersRemove extends Command
{
    protected $signature = 'telegram:users:remove
        {telegram_id : ID pengguna Telegram (bigint)}';

    protected $description = 'Mencabut izin pengguna Telegram tanpa menghapus barisnya.';

    public function handle(): int
    {
        $telegramId = filter_var(
            (string) $this->argument('telegram_id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($telegramId === false) {
            $this->error('telegram_id harus berupa bilangan bulat positif (bigint).');

            return self::FAILURE;
        }

        $user = TelegramUser::query()->find($telegramId);

        if ($user === null) {
            $this->error("Pengguna Telegram {$telegramId} tidak ditemukan.");

            return self::FAILURE;
        }

        if ($user->revoked_at === null) {
            $user->revoked_at = now('UTC');
            $user->save();
        }

        $this->info("Izin pengguna Telegram {$telegramId} dicabut.");

        return self::SUCCESS;
    }
}

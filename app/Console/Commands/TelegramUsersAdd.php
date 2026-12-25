<?php

namespace App\Console\Commands;

use App\Models\TelegramUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TelegramUsersAdd extends Command
{
    protected $signature = 'telegram:users:add
        {telegram_id : ID pengguna Telegram (bigint)}
        {--name= : Nama chat untuk ditampilkan}';

    protected $description = 'Menambahkan pengguna Telegram ke daftar izin atau mengaktifkan kembali pengguna yang dicabut.';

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

        $nameOption = $this->option('name');
        $name = is_string($nameOption) ? trim($nameOption) : '';
        $name = $name === '' ? null : $name;

        DB::transaction(function () use ($telegramId, $name): void {
            $user = TelegramUser::query()->lockForUpdate()->find($telegramId);

            if ($user === null) {
                TelegramUser::create([
                    'telegram_id' => $telegramId,
                    'chat_name' => $name,
                    'started_at' => null,
                    'revoked_at' => null,
                ]);

                return;
            }

            $user->revoked_at = null;

            if ($name !== null) {
                $user->chat_name = $name;
            }

            $user->save();
        });

        $this->info("Pengguna Telegram {$telegramId} aktif di daftar izin.");

        return self::SUCCESS;
    }
}

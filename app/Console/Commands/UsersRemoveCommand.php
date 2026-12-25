<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class UsersRemoveCommand extends Command
{
    protected $signature = 'users:remove {email : Email akun admin yang dihapus}';

    protected $description = 'Menghapus akun admin sehingga tidak dapat login lagi lewat Google OAuth.';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Format email tidak valid.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user instanceof User) {
            $this->error('Akun tidak ditemukan.');

            return self::FAILURE;
        }

        $user->delete();
        $this->info("Akun {$email} dihapus.");

        return self::SUCCESS;
    }
}

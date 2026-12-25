<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class UsersAddCommand extends Command
{
    protected $signature = 'users:add {email : Email akun admin} {--role=admin : Peran akun (admin atau developer)}';

    protected $description = 'Menambahkan akun admin yang diizinkan login lewat Google OAuth.';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $role = strtolower(trim((string) $this->option('role')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Format email tidak valid.');

            return self::FAILURE;
        }

        if (! in_array($role, ['admin', 'developer'], true)) {
            $this->error('Peran harus admin atau developer.');

            return self::FAILURE;
        }

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('Email sudah terdaftar.');

            return self::FAILURE;
        }

        User::query()->create([
            'name' => $email,
            'email' => $email,
            'role' => $role,
        ]);

        $this->info("Akun {$email} ({$role}) ditambahkan.");

        return self::SUCCESS;
    }
}

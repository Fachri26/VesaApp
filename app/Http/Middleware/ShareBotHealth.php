<?php

namespace App\Http\Middleware;

use App\Models\ReminderLog;
use App\Models\TelegramUser;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ShareBotHealth
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            Inertia::share([
                'bot' => [
                    'health' => [
                        'warning' => $this->warning(),
                    ],
                ],
            ]);
        }

        return $next($request);
    }

    private function warning(): ?string
    {
        $hasRecipient = TelegramUser::query()
            ->whereNull('revoked_at')
            ->whereNotNull('started_at')
            ->exists();

        if (! $hasRecipient) {
            return 'Bot Telegram belum di-/start oleh teknisi. Buka Pengaturan untuk menghubungkan akun Telegram.';
        }

        $latest = ReminderLog::query()
            ->where(function ($query): void {
                $query->whereNotNull('sent_at')->orWhereNotNull('failed_at');
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        if ($latest !== null && $latest->failed_at !== null && $latest->sent_at === null) {
            if ($latest->kind === 'susulan_30') {
                return 'Pengingat 30 menit gagal terkirim. Periksa koneksi bot Telegram di Pengaturan.';
            }

            return 'Pengingat pagi gagal terkirim. Periksa koneksi bot Telegram di Pengaturan.';
        }

        return null;
    }
}

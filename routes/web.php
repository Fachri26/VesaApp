<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Telegram\WebhookController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', fn () => Inertia::render('Auth/Login'))->name('login');
});

Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])
    ->middleware('throttle:login')
    ->name('auth.google.redirect');

Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('throttle:oauth-callback')
    ->name('auth.google.callback');

Route::post('/logout', [GoogleAuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth', 'admin'])->group(function (): void {
    Route::get('/', fn () => Inertia::render('Welcome'))->name('home');
    Route::get('/beranda', fn () => Inertia::render('Beranda'))->name('beranda');
});

Route::post('/telegram/webhook', WebhookController::class)
    ->middleware('throttle:telegram-webhook')
    ->name('telegram.webhook');

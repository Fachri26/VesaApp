<?php

use App\Http\Controllers\Telegram\WebhookController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Inertia::render('Welcome'))->name('home');

Route::post('/telegram/webhook', WebhookController::class)
    ->middleware('throttle:telegram-webhook')
    ->name('telegram.webhook');

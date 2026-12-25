<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Telegram\WebhookController;
use App\Http\Controllers\Web\ClientContactController;
use App\Http\Controllers\Web\ClientController;
use App\Http\Controllers\Web\ConflictController;
use App\Http\Controllers\Web\ContactAliasController;
use App\Http\Controllers\Web\ContactController;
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

    Route::get('/klien', [ClientController::class, 'index'])->name('clients.index');
    Route::get('/klien/baru', [ClientController::class, 'create'])->name('clients.create');
    Route::post('/klien', [ClientController::class, 'store'])->name('clients.store');
    Route::get('/klien/{client}', [ClientController::class, 'show'])->name('clients.show');
    Route::get('/klien/{client}/ubah', [ClientController::class, 'edit'])->name('clients.edit');
    Route::put('/klien/{client}', [ClientController::class, 'update'])->name('clients.update');
    Route::post('/klien/{client}/arsipkan', [ClientController::class, 'archive'])->name('clients.archive');
    Route::delete('/klien/{client}', [ClientController::class, 'destroy'])->name('clients.destroy');
    Route::post('/klien/{client}/kontak/{contact}', [ClientContactController::class, 'attach'])->name('clients.contacts.attach');
    Route::delete('/klien/{client}/kontak/{contact}', [ClientContactController::class, 'detach'])->name('clients.contacts.detach');

    Route::get('/kontak/baru', [ContactController::class, 'create'])->name('contacts.create');
    Route::post('/kontak', [ContactController::class, 'store'])->name('contacts.store');
    Route::get('/kontak/{contact}/ubah', [ContactController::class, 'edit'])->name('contacts.edit');
    Route::put('/kontak/{contact}', [ContactController::class, 'update'])->name('contacts.update');
    Route::delete('/kontak/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
    Route::post('/kontak/{contact}/alias', [ContactAliasController::class, 'store'])->name('contacts.aliases.store');
    Route::delete('/kontak/{contact}/alias/{alias}', [ContactAliasController::class, 'destroy'])->name('contacts.aliases.destroy');

    Route::post('/perlu-ditinjau/bentrok/{conflictCase}/selesaikan', [ConflictController::class, 'resolve'])
        ->middleware('throttle:replay')
        ->name('conflicts.resolve');
});

Route::post('/telegram/webhook', WebhookController::class)
    ->middleware('throttle:telegram-webhook')
    ->name('telegram.webhook');

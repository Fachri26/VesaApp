<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Telegram\WebhookController;
use App\Http\Controllers\Web\BusinessAssetController;
use App\Http\Controllers\Web\BusinessProfileController;
use App\Http\Controllers\Web\CashReportController;
use App\Http\Controllers\Web\ClientContactController;
use App\Http\Controllers\Web\ClientController;
use App\Http\Controllers\Web\ClientMergeController;
use App\Http\Controllers\Web\ContactAliasController;
use App\Http\Controllers\Web\ContactController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DataExportController;
use App\Http\Controllers\Web\DocumentController;
use App\Http\Controllers\Web\DocumentFinalizeController;
use App\Http\Controllers\Web\DocumentUnlockController;
use App\Http\Controllers\Web\ExpenseCategoryController;
use App\Http\Controllers\Web\ExpenseController;
use App\Http\Controllers\Web\PaymentController;
use App\Http\Controllers\Web\PortalLinkController;
use App\Http\Controllers\Web\ReceiptController;
use App\Http\Controllers\Web\ReceivableController;
use App\Http\Controllers\Web\ReplayController;
use App\Http\Controllers\Web\ReviewController;
use App\Http\Controllers\Web\ScheduleController;
use App\Http\Controllers\Web\SettingsController;
use App\Http\Controllers\Web\UnitController;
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
    Route::get('/beranda', [DashboardController::class, 'index'])->name('beranda');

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
    Route::get('/klien/{client}/gabung', [ClientMergeController::class, 'preview'])->name('clients.merge.preview');
    Route::post('/klien/{client}/gabung', [ClientMergeController::class, 'store'])->name('clients.merge.store');
    Route::post('/klien/{client}/gabung/tandai', [ClientMergeController::class, 'mark'])->name('clients.merge.mark');

    Route::get('/jadwal', [ScheduleController::class, 'index'])->name('schedules.index');
    Route::get('/jadwal/baru', [ScheduleController::class, 'create'])->name('schedules.create');
    Route::post('/jadwal', [ScheduleController::class, 'store'])->name('schedules.store');
    Route::get('/jadwal/{schedule}/ubah', [ScheduleController::class, 'edit'])->name('schedules.edit');
    Route::put('/jadwal/{schedule}', [ScheduleController::class, 'update'])->name('schedules.update');
    Route::post('/jadwal/{schedule}/selesai', [ScheduleController::class, 'complete'])->name('schedules.complete');
    Route::post('/jadwal/{schedule}/batalkan', [ScheduleController::class, 'cancel'])->name('schedules.cancel');
    Route::post('/jadwal/{schedule}/tautan', [PortalLinkController::class, 'issueSchedule'])
        ->name('portal-links.schedules.store');

    Route::get('/pengeluaran', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::get('/pengeluaran/baru', [ExpenseController::class, 'create'])->name('expenses.create');
    Route::post('/pengeluaran', [ExpenseController::class, 'store'])->name('expenses.store');
    Route::post('/pengeluaran/tagihkan', [ExpenseController::class, 'bill'])->name('expenses.bill');
    Route::get('/pengeluaran/kategori', [ExpenseCategoryController::class, 'index'])->name('expenses.categories.index');
    Route::post('/pengeluaran/kategori', [ExpenseCategoryController::class, 'store'])->name('expenses.categories.store');
    Route::put('/pengeluaran/kategori/{category}', [ExpenseCategoryController::class, 'update'])->name('expenses.categories.update');
    Route::get('/pengeluaran/{expense}/ubah', [ExpenseController::class, 'edit'])->name('expenses.edit');
    Route::put('/pengeluaran/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');
    Route::delete('/pengeluaran/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');

    Route::get('/dokumen', [DocumentController::class, 'index'])->name('documents.index');
    Route::get('/dokumen/baru', [DocumentController::class, 'create'])->name('documents.create');
    Route::post('/dokumen', [DocumentController::class, 'store'])->name('documents.store');
    Route::get('/dokumen/kwitansi/baru', [ReceiptController::class, 'create'])->name('receipts.create');
    Route::post('/dokumen/kwitansi', [ReceiptController::class, 'store'])->name('receipts.store');
    Route::get('/dokumen/kwitansi/{document}/ubah', [ReceiptController::class, 'edit'])->name('receipts.edit');
    Route::put('/dokumen/kwitansi/{document}', [ReceiptController::class, 'update'])->name('receipts.update');
    Route::delete('/dokumen/kwitansi/{document}', [ReceiptController::class, 'destroy'])->name('receipts.destroy');
    Route::post('/dokumen/kwitansi/{document}/finalkan', [ReceiptController::class, 'finalize'])
        ->name('receipts.finalize');
    Route::post('/dokumen/{document}/kwitansi-dari-pembayaran', [ReceiptController::class, 'fromPayments'])
        ->middleware('throttle:payment')
        ->name('receipts.from-payments');
    Route::get('/dokumen/{document}', [DocumentController::class, 'show'])->name('documents.show');
    Route::get('/dokumen/{document}/ubah', [DocumentController::class, 'edit'])->name('documents.edit');
    Route::put('/dokumen/{document}', [DocumentController::class, 'update'])->name('documents.update');
    Route::delete('/dokumen/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
    Route::post('/dokumen/{document}/jadikan-invoice', [DocumentController::class, 'convertQuote'])->name('documents.convert');
    Route::post('/dokumen/{document}/finalkan', [DocumentFinalizeController::class, 'store'])->name('documents.finalize');
    Route::get('/dokumen/{document}/pdf', [DocumentFinalizeController::class, 'pdf'])->name('documents.pdf');
    Route::get('/dokumen/{document}/versi/{version}/pdf', [DocumentFinalizeController::class, 'pdfVersion'])
        ->whereNumber('version')
        ->name('documents.pdf.version');
    Route::post('/dokumen/{document}/buka-kunci', [DocumentUnlockController::class, 'unlock'])->name('documents.unlock');
    Route::post('/dokumen/{document}/ganti-baru', [DocumentUnlockController::class, 'replace'])->name('documents.replace');
    Route::post('/dokumen/{document}/pembayaran', [PaymentController::class, 'store'])
        ->middleware('throttle:payment')
        ->name('payments.store');
    Route::post('/dokumen/{document}/menunggu-cair', [DocumentController::class, 'markWaiting'])
        ->middleware('throttle:payment')
        ->name('documents.waiting');
    Route::post('/dokumen/{document}/batalkan', [DocumentController::class, 'cancel'])
        ->middleware('throttle:payment')
        ->name('documents.cancel');
    Route::post('/pembayaran/{payment}/balik', [PaymentController::class, 'reverse'])
        ->middleware('throttle:payment')
        ->name('payments.reverse');

    Route::get('/piutang', [ReceivableController::class, 'index'])->name('receivables.index');

    Route::get('/rekap-kas', [CashReportController::class, 'index'])->name('cash-report.index');
    Route::get('/rekap-kas/ekspor', [CashReportController::class, 'exportCsv'])
        ->middleware('throttle:export')
        ->name('cash-report.export');
    Route::get('/rekap-kas/ekspor/csv', [CashReportController::class, 'exportCsv'])
        ->middleware('throttle:export')
        ->name('cash-report.export.csv');
    Route::get('/rekap-kas/ekspor/xlsx', [CashReportController::class, 'exportXlsx'])
        ->middleware('throttle:export')
        ->name('cash-report.export.xlsx');

    Route::get('/unit', [UnitController::class, 'index'])->name('units.index');
    Route::get('/unit/baru', [UnitController::class, 'create'])->name('units.create');
    Route::post('/unit', [UnitController::class, 'store'])->name('units.store');
    Route::get('/unit/{unit}', [UnitController::class, 'show'])->name('units.show');
    Route::post('/unit/{unit}/catatan', [UnitController::class, 'storeNote'])->name('units.notes.store');
    Route::post('/unit/{unit}/checklist', [UnitController::class, 'updateChecklist'])->name('units.checklist.update');
    Route::post('/unit/{unit}/transisi', [UnitController::class, 'transition'])->name('units.transition');
    Route::post('/unit/{unit}/persetujuan', [UnitController::class, 'approve'])->name('units.approve');
    Route::post('/unit/{unit}/tautan', [PortalLinkController::class, 'issueUnit'])
        ->name('portal-links.units.store');
    Route::delete('/tautan-portal/{accessToken}', [PortalLinkController::class, 'revoke'])
        ->name('portal-links.revoke');

    Route::get('/pengaturan', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/pengaturan/telegram', [SettingsController::class, 'updateBot'])->name('settings.bot.update');
    Route::put('/pengaturan/ambang', [SettingsController::class, 'updateThresholds'])->name('settings.thresholds.update');
    Route::put('/pengaturan/pengingat', [SettingsController::class, 'updateReminder'])->name('settings.reminder.update');
    Route::put('/pengaturan/bentrok', [SettingsController::class, 'updateConflictOptions'])->name('settings.conflicts.update');
    Route::put('/pengaturan/parser', [SettingsController::class, 'updateParser'])->name('settings.parser.update');
    Route::get('/pengaturan/profil', [BusinessProfileController::class, 'edit'])->name('settings.profile.edit');
    Route::put('/pengaturan/profil', [BusinessProfileController::class, 'update'])->name('settings.profile.update');
    Route::post('/pengaturan/profil/aset/{asset}', [BusinessProfileController::class, 'updateAsset'])->name('settings.profile.asset.update');
    Route::delete('/pengaturan/profil/aset/{asset}', [BusinessProfileController::class, 'deleteAsset'])->name('settings.profile.asset.delete');
    Route::get('/pengaturan/profil/aset/{asset}', [BusinessAssetController::class, 'show'])
        ->middleware('signed')
        ->name('business.assets.show');

    Route::get('/pengaturan/ekspor', [DataExportController::class, 'index'])->name('settings.exports.index');
    Route::post('/pengaturan/ekspor', [DataExportController::class, 'store'])
        ->middleware('throttle:export')
        ->name('settings.exports.store');
    Route::get('/pengaturan/ekspor/{export}/unduh', [DataExportController::class, 'download'])
        ->where('export', '[A-Za-z0-9._-]+')
        ->name('settings.exports.download');
    Route::delete('/pengaturan/ekspor/{export}', [DataExportController::class, 'destroy'])
        ->where('export', '[A-Za-z0-9._-]+')
        ->name('settings.exports.destroy');

    Route::get('/kontak/baru', [ContactController::class, 'create'])->name('contacts.create');
    Route::post('/kontak', [ContactController::class, 'store'])->name('contacts.store');
    Route::get('/kontak/{contact}/ubah', [ContactController::class, 'edit'])->name('contacts.edit');
    Route::put('/kontak/{contact}', [ContactController::class, 'update'])->name('contacts.update');
    Route::delete('/kontak/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
    Route::post('/kontak/{contact}/alias', [ContactAliasController::class, 'store'])->name('contacts.aliases.store');
    Route::delete('/kontak/{contact}/alias/{alias}', [ContactAliasController::class, 'destroy'])->name('contacts.aliases.destroy');

    Route::get('/perlu-ditinjau', [ReviewController::class, 'index'])->name('review.index');
    Route::post('/perlu-ditinjau/konfirmasi/{type}/{id}', [ReviewController::class, 'confirm'])
        ->whereIn('type', ['schedule', 'expense'])
        ->whereNumber('id')
        ->middleware('throttle:replay')
        ->name('review.confirm');
    Route::post('/perlu-ditinjau/pesan/{messageId}/proses-ulang', [ReviewController::class, 'replay'])
        ->whereNumber('messageId')
        ->middleware('throttle:replay')
        ->name('review.replay');
    Route::post('/perlu-ditinjau/pesan/{messageId}/abaikan', [ReviewController::class, 'ignoreMessage'])
        ->whereNumber('messageId')
        ->middleware('throttle:replay')
        ->name('review.ignore');
    Route::put('/perlu-ditinjau/{type}/{id}', [ReviewController::class, 'update'])
        ->whereIn('type', ['schedule', 'expense'])
        ->whereNumber('id')
        ->middleware('throttle:replay')
        ->name('review.update');
    Route::delete('/perlu-ditinjau/{type}/{id}', [ReviewController::class, 'destroy'])
        ->whereIn('type', ['schedule', 'expense'])
        ->whereNumber('id')
        ->middleware('throttle:replay')
        ->name('review.destroy');
    Route::post('/perlu-ditinjau/bentrok/{conflictCase}/selesaikan', [ReviewController::class, 'resolveConflict'])
        ->middleware('throttle:replay')
        ->name('conflicts.resolve');

    Route::post('/proses-ulang/terapkan', [ReplayController::class, 'apply'])
        ->middleware('throttle:replay')
        ->name('replays.apply');
    Route::post('/proses-ulang/pesan/{messageId}', [ReplayController::class, 'storeFailed'])
        ->whereNumber('messageId')
        ->middleware('throttle:replay')
        ->name('replays.store-failed');
    Route::post('/proses-ulang/{entryType}/{entryId}', [ReplayController::class, 'store'])
        ->whereIn('entryType', ['schedule', 'expense'])
        ->whereNumber('entryId')
        ->middleware('throttle:replay')
        ->name('replays.store');
});

Route::post('/telegram/webhook', WebhookController::class)
    ->middleware('throttle:telegram-webhook')
    ->name('telegram.webhook');

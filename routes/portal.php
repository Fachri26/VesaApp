<?php

use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\Portal\PortalDocumentController;
use App\Http\Middleware\HandlePortalInertiaRequests;
use App\Http\Middleware\ResolvePortalToken;
use Illuminate\Support\Facades\Route;

Route::get('/s/{token}', [PortalController::class, 'show'])
    ->middleware([ResolvePortalToken::class, HandlePortalInertiaRequests::class])
    ->name('portal.show');

Route::get('/portal/{token}/dokumen/{document}', [PortalController::class, 'documentRedirect'])
    ->middleware(ResolvePortalToken::class)
    ->whereNumber('document')
    ->name('portal.document.redirect');

Route::get('/portal/berkas/{document}', [PortalDocumentController::class, 'file'])
    ->middleware('signed')
    ->whereNumber('document')
    ->name('portal.document.file');

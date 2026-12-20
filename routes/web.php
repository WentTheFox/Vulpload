<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\DomainsController;
use App\Http\Controllers\PublicSharedFolderController;
use App\Http\Controllers\UploadFoldersController;
use App\Http\Controllers\UploadsController;
use App\Services\DomainVerifier;
use Illuminate\Support\Facades\Route;

// ---- Public: answered on every domain (primary, secondary and the APP_URL host)

Route::get('/health', [AppController::class, 'health']);
// For the TLS proxy: may a certificate be issued for this name? (see DomainsController::allowed)
Route::get('/internal/domain-check', [DomainsController::class, 'allowed'])->middleware('throttle:60,1');
// What the domain check requests on a custom domain's names (see DomainVerifier), also before the domain is verified
Route::get(DomainVerifier::PATH, [DomainsController::class, 'verification'])->middleware('throttle:60,1');

// Folders shared through a secret link: whoever holds it can see and download the files. The page and the zip are
// throttled tightly; the files themselves (thumbnails, the viewer's pictures and the many range requests of a video)
// get a far higher allowance, since one gallery page alone loads dozens of them.
Route::group(['where' => ['token' => '[^/]+', 'uploadId' => '[^/]+']], function () {
    Route::get('/s/{token}', [PublicSharedFolderController::class, 'show'])->middleware('throttle:shared-page')->name('shared.show');
    Route::get('/s/{token}/zip', [PublicSharedFolderController::class, 'zip'])->middleware('throttle:shared-zip')->name('shared.zip');
    Route::middleware('throttle:shared-files')->group(function () {
        Route::get('/s/{token}/{uploadId}/view', [PublicSharedFolderController::class, 'view'])->name('shared.view');
        Route::get('/s/{token}/{uploadId}/thumb', [PublicSharedFolderController::class, 'thumbnail'])->name('shared.thumbnail');
        Route::get('/s/{token}/{uploadId}', [PublicSharedFolderController::class, 'download'])->name('shared.download');
    });
});

// ---- Accounts: the APP_URL host only (see EnsureAppHost). The public domains offer no sign-in or dashboard.

Route::middleware('app.host')->group(function () {
    Route::redirect('/', '/uploads');

    Route::middleware('guest')->group(function () {
        Route::get('/login', [LoginController::class, 'show'])->name('login');
        Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
        Route::get('/login/2fa', [LoginController::class, 'showChallenge'])->name('2fa.challenge');
        Route::post('/login/2fa', [LoginController::class, 'verifyChallenge'])->middleware('throttle:login')->name('2fa.verify');
        Route::get('/register', [RegisterController::class, 'show'])->name('register');
        Route::post('/register', [RegisterController::class, 'register'])->middleware('throttle:login');
        Route::get('/forgot-password', [PasswordResetController::class, 'showRequest'])->name('password.request');
        Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:login')->name('password.email');
        Route::get('/reset-password/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:login')->name('password.update');
    });

    Route::middleware('auth')->group(function () {
        // Sensitive actions (adding or removing a passkey) ask for the password again; the name is what the
        // password.confirm middleware expects, which answers API requests with 423 until this has been called
        Route::post('/confirm-password', [AccountController::class, 'confirmPassword'])->middleware('throttle:login')->name('password.confirm');
        Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

        // The Vue app; client-side routes all get the same shell
        Route::get('/uploads', [AppController::class, 'shell'])->name('app');
        Route::get('/account', [AppController::class, 'shell']);
        Route::get('/domains', [AppController::class, 'shell'])->middleware('admin');

        Route::middleware('throttle:mutations')->group(function () {
            Route::get('/uploads/list', [UploadsController::class, 'list']);
            Route::post('/uploads/upload', [UploadsController::class, 'upload']);
            Route::post('/uploads/regen', [UploadsController::class, 'regen']);
            Route::post('/uploads/move', [UploadsController::class, 'move']);
            Route::post('/uploads/wipe', [UploadsController::class, 'wipe']);
            Route::post('/uploads/protect', [UploadsController::class, 'protectMany']);
            Route::put('/uploads/{id}/protect', [UploadsController::class, 'protect']);

            Route::get('/uploads/folders', [UploadFoldersController::class, 'tree']);
            Route::post('/uploads/folders', [UploadFoldersController::class, 'store']);
            Route::put('/uploads/folders/{id}', [UploadFoldersController::class, 'update']);
            Route::delete('/uploads/folders/{id}', [UploadFoldersController::class, 'destroy']);
            Route::delete('/uploads/folders/{id}/files', [UploadFoldersController::class, 'emptyFolder']);
            Route::post('/uploads/folders/{id}/protect', [UploadFoldersController::class, 'protectFolder']);
            Route::post('/uploads/folders/{id}/regen', [UploadFoldersController::class, 'regenKey']);
            Route::post('/uploads/folders/{id}/share', [UploadFoldersController::class, 'share']);
            Route::put('/uploads/folders/{id}/share/lang', [UploadFoldersController::class, 'shareLang']);
            Route::delete('/uploads/folders/{id}/share', [UploadFoldersController::class, 'unshare']);

            Route::middleware('admin')->group(function () {
                Route::get('/domains/data', [DomainsController::class, 'index']);
                Route::post('/domains', [DomainsController::class, 'store']);
                Route::post('/domains/{id}/verify', [DomainsController::class, 'verify']);
                Route::put('/domains/{id}/cloudflare', [DomainsController::class, 'saveCloudflare']);
                Route::delete('/domains/{id}/cloudflare', [DomainsController::class, 'removeCloudflare']);
                Route::post('/domains/{id}/cloudflare/test', [DomainsController::class, 'testCloudflare']);
                Route::delete('/domains/{id}', [DomainsController::class, 'destroy']);
            });

            Route::get('/account/data', [AccountController::class, 'show']);
            Route::put('/account/profile', [AccountController::class, 'profile']);
            Route::put('/account/default-domain', [AccountController::class, 'defaultDomain']);
            Route::put('/account/password', [AccountController::class, 'password']);
            Route::post('/account/2fa/setup', [AccountController::class, 'twoFactorSetup']);
            Route::post('/account/2fa/confirm', [AccountController::class, 'twoFactorConfirm']);
            Route::post('/account/2fa/disable', [AccountController::class, 'twoFactorDisable']);
        });
    });
});

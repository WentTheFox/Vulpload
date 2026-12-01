<?php

use App\Http\Controllers\UploadFileController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureAppHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrustHosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Uploaded files: no session, cookies or CSRF, which a file URL (cached by a CDN) must never carry
            Route::get('/{file}', UploadFileController::class)->where('file', '[^/.][^/]*\.[^/]+')->name('uploads.file');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->use([TrustHosts::class]);
        $middleware->web(append: [SetLocale::class]);
        $middleware->alias(['app.host' => EnsureAppHost::class, 'admin' => EnsureAdmin::class]);
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

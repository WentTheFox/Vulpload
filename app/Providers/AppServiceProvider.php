<?php

namespace App\Providers;

use App\Services\CdnPurge;
use App\Services\Dns\DnsResolver;
use App\Services\Dns\PhpDnsResolver;
use App\Services\Domains;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Domains::class);
        $this->app->singleton(CdnPurge::class);
        $this->app->bind(DnsResolver::class, PhpDnsResolver::class);
    }

    public function boot(): void
    {
        // The API documentation is public: it describes endpoints that are secured by their own keys
        Gate::define('viewApiDocs', fn ($user = null) => true);

        // Named limiters are counted separately; a plain "throttle:N,M" would share one counter between routes
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(400)->by($r->ip()));
        RateLimiter::for('shared-page', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));
        RateLimiter::for('shared-zip', fn (Request $r) => Limit::perMinute(20)->by($r->ip()));
        RateLimiter::for('shared-files', fn (Request $r) => Limit::perMinute(1200)->by($r->ip()));
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(8)->by(strtolower((string) $r->input('email')).'|'.$r->ip()));
        RateLimiter::for('mutations', fn (Request $r) => Limit::perMinute(300)->by($r->user()?->id ?? $r->ip()));
    }
}

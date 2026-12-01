<?php

namespace App\Http\Middleware;

use App\Services\Domains;
use Illuminate\Http\Middleware\TrustHosts as Middleware;

/** Only the APP_URL host and the verified custom domains (each with its `i.` files host) are answered to. */
class TrustHosts extends Middleware
{
    public function hosts(): array
    {
        try {
            return app(Domains::class)->trustedHostPatterns();
        } catch (\Throwable) {
            // Before the database is reachable or migrated: the app host alone
            return ['^(i\.)?'.preg_quote(app(Domains::class)->appHost()).'$'];
        }
    }
}

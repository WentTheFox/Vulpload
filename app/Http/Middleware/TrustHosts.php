<?php

namespace App\Http\Middleware;

use App\Services\Domains;
use Illuminate\Http\Middleware\TrustHosts as Middleware;

/** Only the primary and secondary domains (and the APP_URL host) are answered to. */
class TrustHosts extends Middleware
{
    public function hosts(): array
    {
        return app(Domains::class)->trustedHostPatterns();
    }
}

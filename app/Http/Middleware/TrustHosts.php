<?php

namespace App\Http\Middleware;

use App\Services\Domains;
use App\Services\DomainVerifier;
use Illuminate\Http\Middleware\TrustHosts as Middleware;

/** Only the APP_URL host and the verified custom domains (each with its `i.` files host) are answered to. */
class TrustHosts extends Middleware
{
    /** The TLS proxy's certificate question comes from inside the network, under the proxy's own service name; the verification file is asked on names that are not trusted yet. */
    public function handle($request, $next)
    {
        if ($request->is('internal/domain-check', ltrim(DomainVerifier::PATH, '/'))) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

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

<?php

namespace App\Http\Middleware;

use App\Services\Domains;
use App\Services\DomainVerifier;
use Illuminate\Http\Middleware\TrustHosts as Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

/** Only the APP_URL host and the verified custom domains (with their aliases) are answered to. */
class TrustHosts extends Middleware
{
    /** The TLS proxy's certificate question comes from inside the network, under the proxy's own service name; the verification file is asked on names that are not trusted yet. */
    public function handle($request, $next)
    {
        if ($request->is('internal/domain-check', ltrim(DomainVerifier::PATH, '/'))) {
            return $next($request);
        }

        // An unknown host is refused here, as a plain 400, before anything is routed or rendered. Left to Symfony it fails
        // later, the first time something asks the request for its host, and when that is the error page itself (a 404 view
        // building a URL) the answer becomes a 500.
        if (! $this->trusts($request)) {
            return new Response('Bad Request', 400, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }

        return parent::handle($request, $next);
    }

    /** Whether the Host of the request is the dashboard host or a verified domain (or alias). Always checked, also where Laravel's own check is switched off (local, tests). */
    private function trusts(Request $request): bool
    {
        try {
            $host = $request->getHost();
        } catch (SuspiciousOperationException) {
            return false;
        }

        foreach ($this->hosts() as $pattern) {
            if (preg_match('{'.$pattern.'}i', $host) === 1) {
                return true;
            }
        }

        return false;
    }

    public function hosts(): array
    {
        try {
            return app(Domains::class)->trustedHostPatterns();
        } catch (\Throwable) {
            // Before the database is reachable or migrated: the app host alone
            return ['^'.preg_quote(app(Domains::class)->appHost()).'$'];
        }
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\Domains;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in, the dashboard, the account and passkeys exist on the APP_URL host only. The public domains (primary and
 * secondary) offer nothing but share links, the upload API and file access, so anything else is simply not found there.
 */
class EnsureAppHost
{
    public function __construct(private readonly Domains $domains) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(strcasecmp($request->getHost(), $this->domains->appHost()) === 0, 404);

        return $next($request);
    }
}

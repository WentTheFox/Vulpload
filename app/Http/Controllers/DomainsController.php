<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Services\CloudflareClient;
use App\Services\Domains;
use App\Services\DomainVerifier;
use App\Support\Response;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Custom domains: admins add them and check that their names reach this instance (an HTTP round trip, see DomainVerifier). */
class DomainsController extends Controller
{
    public function __construct(private readonly Domains $domains) {}

    private function json(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'host' => $domain->host,
            'files_host' => $domain->filesHost(),
            'verified' => $domain->isVerified(),
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'last_checked_at' => $domain->last_checked_at?->toIso8601String(),
            'checks' => $domain->last_check ?? [],
            'in_use' => $domain->isInUse(),
            'misconfigured' => $domain->isMisconfigured(),
            'misconfigured_at' => $domain->misconfigured_at?->toIso8601String(),
            'failed_checks' => $domain->failed_checks,
            // The token is write-only: what is shown is only whether there is one, never the token
            'cloudflare_configured' => $domain->hasCloudflare(),
            'cloudflare_zone_id' => $domain->cloudflare_zone_id,
            'cloudflare_last_purged_at' => $domain->cloudflare_last_purged_at?->toIso8601String(),
            'cloudflare_last_error' => $domain->cloudflare_last_error,
        ];
    }

    public function index()
    {
        return Response::done([
            'target' => $this->domains->cnameTarget(),
            'domains' => Domain::orderBy('host')->get()->map(fn (Domain $d) => $this->json($d))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['host' => strtolower(trim((string) $request->input('host')))]);
        $data = $request->validate([
            'host' => [
                'required', 'string', 'max:253',
                // A hostname with at least one dot: no scheme, port or path, and no wildcard
                'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',
                Rule::unique('domains', 'host'),
                // The instance's own host is the default domain, and `i.` is reserved for the file host
                Rule::notIn([$this->domains->appHost()]),
                'not_regex:/^i\./',
            ],
        ]);

        $domain = Domain::create(['host' => $data['host'], 'created_by' => $request->user()->id]);

        return Response::done($this->json($domain));
    }

    // The verifier comes in as a method argument: controller instances are reused, and it holds the DNS resolver
    public function verify(string $id, DomainVerifier $verifier)
    {
        $domain = Domain::findOrFail($id);

        try {
            return Response::done($this->json($verifier->verify($domain)));
        } catch (LockTimeoutException) {
            return Response::fail(__('domains.check-running'));
        }
    }

    /** Sets the Cloudflare zone and token used to purge the domain's deleted images from the cache. A blank token keeps the current one. */
    public function saveCloudflare(Request $request, string $id)
    {
        $domain = Domain::findOrFail($id);
        $data = $request->validate([
            'zone_id' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/i'],
            'api_token' => [filled($domain->cloudflare_api_token) ? 'nullable' : 'required', 'string', 'min:20', 'max:255'],
        ]);

        $domain->forceFill([
            'cloudflare_zone_id' => strtolower($data['zone_id']),
            'cloudflare_api_token' => $data['api_token'] ?? $domain->cloudflare_api_token,
            // New credentials: what was recorded about the old ones no longer applies
            'cloudflare_last_purged_at' => null,
            'cloudflare_last_error' => null,
        ])->save();

        return Response::done($this->json($domain));
    }

    public function removeCloudflare(string $id)
    {
        $domain = Domain::findOrFail($id);
        $domain->forceFill([
            'cloudflare_zone_id' => null, 'cloudflare_api_token' => null,
            'cloudflare_last_purged_at' => null, 'cloudflare_last_error' => null,
        ])->save();

        return Response::done($this->json($domain));
    }

    /**
     * Purges one URL that does not exist from the zone: harmless, and it proves what matters - the zone ID is right and
     * the token may purge it (a token with only "Cache Purge" cannot read the zone, so reading it would prove nothing). The
     * outcome is recorded like a real purge's.
     */
    public function testCloudflare(string $id, CloudflareClient $cloudflare)
    {
        $domain = Domain::findOrFail($id);
        if (! $domain->hasCloudflare()) {
            return Response::fail(__('domains.cloudflare-not-configured'));
        }

        $result = $cloudflare->purgeFiles($domain->cloudflare_zone_id, $domain->cloudflare_api_token, ["https://{$domain->filesHost()}/.vulpload-purge-test"]);
        $domain->forceFill($result->succeeded()
            ? ['cloudflare_last_purged_at' => now(), 'cloudflare_last_error' => null]
            : ['cloudflare_last_error' => $result->message])->save();

        return Response::done($this->json($domain));
    }

    public function destroy(string $id)
    {
        $domain = Domain::findOrFail($id);
        if ($domain->isInUse()) {
            return Response::fail(__('domains.in-use'));
        }
        $domain->delete();

        return Response::done();
    }

    /**
     * What the verifier asks for, on `<host>` and `i.<host>`: the domain's token, for names an admin has added (verified or not,
     * which is how they become verified), 404 for everything else. Answered for any Host (see TrustHosts), but only ever this.
     */
    public function verification(Request $request)
    {
        $host = strtolower($request->getHost());
        $domain = Domain::where('host', str_starts_with($host, 'i.') ? substr($host, 2) : $host)->first();
        abort_if($domain === null, 404);

        // The token changes with every check, so an answer from any cache (browser, CDN, proxy) must never be reused
        return response($domain->verification_token, 200)->withHeaders([
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'CDN-Cache-Control' => 'no-store',
            'Surrogate-Control' => 'no-store',
        ]);
    }

    /**
     * Asked by the TLS proxy (Caddy's on-demand TLS `ask`) before it obtains a certificate for a name: 200 only for the
     * names an admin has added, so certificates can't be requested for arbitrary domains pointed at it. Unverified ones
     * count: the HTTP check that verifies a domain may need the https certificate first (the proxy redirects http to it).
     */
    public function allowed(Request $request)
    {
        $host = strtolower((string) $request->query('domain'));

        $served = $host !== '' && $this->domains->isKnownHost($host);

        return response($served ? 'ok' : 'unknown', $served ? 200 : 404)->header('Content-Type', 'text/plain');
    }
}

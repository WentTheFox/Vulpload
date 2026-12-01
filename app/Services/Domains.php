<?php

namespace App\Services;

use App\Models\Domain;
use Illuminate\Support\Facades\Cache;

/**
 * The hosts Vulpload serves. The host of APP_URL is the default domain (sign-in, the dashboard, and the default for
 * share links and files); admins can add custom domains, which count once verified. A folder or upload refers to its
 * domain by id, null meaning the default.
 */
class Domains
{
    /** Host of APP_URL: the only one that offers sign-in and the dashboard. */
    public function appHost(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /** What a custom domain's names have to point at (DNS), and so what answers its verification request. */
    public function cnameTarget(): string
    {
        return $this->appHost();
    }

    /** @return array<string, array{host: string, verified: bool, misconfigured: bool, cdn: bool}> every custom domain, by id (cached briefly) */
    private function all(): array
    {
        return Cache::remember(Domain::CACHE_KEY, 300, fn () => Domain::query()->get()->mapWithKeys(
            fn (Domain $d) => [$d->id => ['host' => $d->host, 'verified' => $d->isVerified(), 'misconfigured' => $d->isMisconfigured(), 'cdn' => $d->hasCloudflare()]]
        )->all());
    }

    /** @return array<string, string> verified custom domains, id => host */
    public function verified(): array
    {
        return array_map(fn ($d) => $d['host'], array_filter($this->all(), fn ($d) => $d['verified']));
    }

    /**
     * The id if it is a verified custom domain a new upload may be served from, otherwise null. The APP_URL host is only
     * where the dashboard lives: it is not a domain for files or share links, so with no verified domain there is nothing to upload to.
     */
    public function usableId(?string $domainId): ?string
    {
        return $domainId !== null && isset($this->verified()[$domainId]) ? $domainId : null;
    }

    /** Whether new uploads are refused for this domain: it is verified but its scheduled probes keep failing. */
    public function blocksUploads(?string $domainId): bool
    {
        $domain = $domainId !== null ? ($this->all()[$domainId] ?? null) : null;

        return $domain !== null && $domain['verified'] && $domain['misconfigured'];
    }

    /**
     * The host whose file host (i.<host>) has to be purged from Cloudflare when a file of this domain is deleted, or null
     * when the domain has no Cloudflare credentials. Its own host, verified or not: that is where the file was served.
     */
    public function cdnHost(?string $domainId): ?string
    {
        $domain = $domainId !== null ? ($this->all()[$domainId] ?? null) : null;

        return $domain !== null && $domain['cdn'] ? $domain['host'] : null;
    }

    /** The host a domain id stands for; the default domain for null, an unknown id or one that is no longer verified. */
    public function hostFor(?string $domainId): string
    {
        $domain = $domainId !== null ? ($this->all()[$domainId] ?? null) : null;

        return $domain !== null && $domain['verified'] ? $domain['host'] : $this->appHost();
    }

    /** Base URL of the file host (i.<domain>), without a trailing slash. */
    public function imageHost(?string $domainId): string
    {
        return config('vulpload.image_scheme').'://i.'.($this->hostFor($domainId) ?: 'localhost');
    }

    /** The id of the verified custom domain with this host, if there is one. */
    public function idForHost(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));

        return $host === '' ? null : (array_search($host, $this->verified(), true) ?: null);
    }

    /** Whether this is a name Vulpload answers for: the default domain or a verified one, with or without `i.`. */
    public function isServedHost(string $host): bool
    {
        $host = strtolower($host);
        $bare = str_starts_with($host, 'i.') ? substr($host, 2) : $host;

        return $host === $this->appHost() || $bare === $this->appHost() || in_array($bare, $this->verified(), true);
    }

    /**
     * Whether an admin has added this name (the default domain, or a custom domain verified or not, with or without `i.`).
     * Only for the TLS proxy's `ask`: a new domain needs its certificate before it can pass the HTTP check that verifies it.
     */
    public function isKnownHost(string $host): bool
    {
        $host = strtolower($host);
        $bare = str_starts_with($host, 'i.') ? substr($host, 2) : $host;

        return $bare === $this->appHost() || in_array($bare, array_column($this->all(), 'host'), true);
    }

    /** Hosts the application answers on (for TrustHosts). */
    public function trustedHostPatterns(): array
    {
        $hosts = array_filter([$this->appHost(), ...array_values($this->verified())]);

        return array_map(fn (string $host) => '^(i\.)?'.preg_quote($host).'$', $hosts);
    }
}

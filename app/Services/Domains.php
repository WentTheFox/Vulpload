<?php

namespace App\Services;

use App\Models\Domain;
use Illuminate\Support\Facades\Cache;

/**
 * The hosts Vulpload serves. The host of APP_URL is only where the dashboard lives; files, share links and the upload API are
 * served from the custom domains admins add (each ONE hostname, which counts once verified), plus the aliases they carry.
 * A folder or upload refers to its domain by id.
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

    /** @return array<string, array{host: string, aliases: list<string>, verified: bool, misconfigured: bool, cdn: bool}> every custom domain, by id (cached briefly) */
    private function all(): array
    {
        return Cache::remember(Domain::CACHE_KEY, 300, fn () => Domain::query()->get()->mapWithKeys(
            fn (Domain $d) => [$d->id => ['host' => $d->host, 'aliases' => array_map('strtolower', $d->aliasList()), 'verified' => $d->isVerified(), 'misconfigured' => $d->isMisconfigured(), 'cdn' => $d->hasCloudflare()]]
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
     * The host to purge from Cloudflare when a file of this domain is deleted, or null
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

    /** Base URL of the domain (scheme and host), without a trailing slash: files, share links and the API are all served there. */
    public function imageHost(?string $domainId): string
    {
        return config('vulpload.image_scheme').'://'.($this->hostFor($domainId) ?: 'localhost');
    }

    /**
     * Whether a file (or share page) that belongs to this domain may be answered on this host: its own name or an alias. A null
     * domain is the APP_URL host, where files uploaded before domains existed were served.
     */
    public function servesFrom(?string $domainId, string $host): bool
    {
        return $domainId === null ? strtolower($host) === $this->appHost() : $this->idForHost($host) === $domainId;
    }

    /** The id of the verified custom domain this host belongs to (its own name or an alias), if there is one. */
    public function idForHost(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));
        if ($host === '') {
            return null;
        }
        foreach ($this->all() as $id => $domain) {
            if ($domain['verified'] && ($domain['host'] === $host || in_array($host, $domain['aliases'], true))) {
                return $id;
            }
        }

        return null;
    }

    /** Whether this is a name Vulpload answers for: the dashboard host, or a verified domain or one of its aliases. */
    public function isServedHost(string $host): bool
    {
        $host = strtolower($host);

        return $host === $this->appHost() || $this->idForHost($host) !== null;
    }

    /**
     * Whether an admin has added this name (the dashboard host, or a domain or alias, verified or not).
     * Only for the TLS proxy's `ask`: a new domain needs its certificate before it can pass the HTTP check that verifies it.
     */
    public function isKnownHost(string $host): bool
    {
        $host = strtolower($host);
        if ($host === $this->appHost()) {
            return true;
        }
        foreach ($this->all() as $domain) {
            if ($domain['host'] === $host || in_array($host, $domain['aliases'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Every host that is an alias of some domain: a new domain may not take one of them. */
    public function aliasHosts(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn ($d) => $d['aliases'], array_values($this->all())) ?: [[]])));
    }

    /** Hosts the application answers on (for TrustHosts): the dashboard host and every verified domain with its aliases. */
    public function trustedHostPatterns(): array
    {
        $hosts = [$this->appHost()];
        foreach ($this->all() as $domain) {
            if ($domain['verified']) {
                array_push($hosts, $domain['host'], ...$domain['aliases']);
            }
        }

        return array_map(fn (string $host) => '^'.preg_quote($host).'$', array_values(array_unique(array_filter($hosts))));
    }
}

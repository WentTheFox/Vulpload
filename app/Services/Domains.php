<?php

namespace App\Services;

/** The two domains Vulpload serves under, and the hosts derived from them. */
class Domains
{
    public function primary(): ?string
    {
        return config('vulpload.primary_domain') ?: null;
    }

    public function secondary(): ?string
    {
        return config('vulpload.secondary_domain') ?: null;
    }

    /** The domain a file or share lives on; falls back to the primary one when no secondary is configured. */
    public function domain(bool $secondary): ?string
    {
        return ($secondary ? $this->secondary() : null) ?? $this->primary();
    }

    /** Base URL of the static file host (i.<domain>), without a trailing slash. */
    public function imageHost(bool $secondary): string
    {
        $domain = $this->domain($secondary) ?? parse_url((string) config('app.url'), PHP_URL_HOST) ?? 'localhost';

        return config('vulpload.image_scheme').'://i.'.$domain;
    }

    /** Both image hosts, for the Content-Security-Policy of pages that show uploaded files. */
    public function imageHosts(): array
    {
        return array_values(array_unique(array_filter([
            $this->imageHost(false),
            $this->secondary() ? $this->imageHost(true) : null,
        ])));
    }

    /** Hosts the application answers on (for TrustHosts). */
    public function trustedHostPatterns(): array
    {
        $patterns = [];
        foreach (array_filter([$this->primary(), $this->secondary()]) as $domain) {
            $patterns[] = '^(.+\.)?'.preg_quote($domain).'$';
        }
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if ($appHost) {
            $patterns[] = '^'.preg_quote($appHost).'$';
        }

        return $patterns;
    }
}

<?php

namespace App\Services;

use App\Models\Domain;
use App\Services\Dns\DnsResolver;

/**
 * A domain counts as verified when both of its names, `<host>` (pages and API) and `i.<host>` (files), lead to this
 * instance: a CNAME chain that ends at the instance's host (the host of APP_URL), or, where a CNAME is impossible
 * (an apex domain), A/AAAA records that are the instance host's own addresses.
 */
class DomainVerifier
{
    private const MAX_HOPS = 8;

    public function __construct(private readonly DnsResolver $dns, private readonly Domains $domains) {}

    /** @return list<array{name: string, ok: bool, detail: string}> */
    public function checks(string $host): array
    {
        $target = $this->domains->cnameTarget();
        $targetAddresses = $this->dns->addresses($target);

        return array_map(fn (string $name) => $this->checkName($name, $target, $targetAddresses), [$host, 'i.'.$host]);
    }

    /** Checks both names and stores the outcome; the domain is verified only if every check passes. */
    public function verify(Domain $domain): Domain
    {
        $checks = $this->checks($domain->host);
        $domain->last_check = $checks;
        $domain->last_checked_at = now();
        $domain->verified_at = collect($checks)->every(fn ($c) => $c['ok']) ? ($domain->verified_at ?? now()) : null;
        $domain->save();

        return $domain;
    }

    private function checkName(string $name, string $target, array $targetAddresses): array
    {
        $current = $name;
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $next = $this->dns->cnames($current)[0] ?? null;
            if ($next === null) {
                break;
            }
            if ($next === $target) {
                return ['name' => $name, 'ok' => true, 'detail' => "CNAME → $target"];
            }
            $current = $next;
        }

        $addresses = $this->dns->addresses($current);
        if ($addresses !== [] && array_intersect($addresses, $targetAddresses) !== []) {
            return ['name' => $name, 'ok' => true, 'detail' => 'A/AAAA → '.implode(', ', $addresses)];
        }

        return ['name' => $name, 'ok' => false, 'detail' => $current === $name
            ? "no record found; add a CNAME to $target"
            : "ends at $current; expected $target"];
    }
}

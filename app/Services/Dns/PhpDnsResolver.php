<?php

namespace App\Services\Dns;

class PhpDnsResolver implements DnsResolver
{
    public function cnames(string $host): array
    {
        $records = @dns_get_record($host, DNS_CNAME) ?: [];

        return array_values(array_map(fn (array $r) => strtolower(rtrim($r['target'], '.')), $records));
    }

    public function addresses(string $host): array
    {
        $a = @dns_get_record($host, DNS_A) ?: [];
        $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_unique([
            ...array_column($a, 'ip'),
            ...array_map(fn (array $r) => strtolower($r['ipv6']), $aaaa),
        ]));
    }
}

<?php

namespace App\Services\Dns;

interface DnsResolver
{
    /** Targets of the CNAME records of $host (lowercase, no trailing dot); empty when there are none. */
    public function cnames(string $host): array;

    /** IPv4 and IPv6 addresses $host resolves to directly. */
    public function addresses(string $host): array;
}

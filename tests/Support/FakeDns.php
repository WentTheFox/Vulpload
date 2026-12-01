<?php

namespace Tests\Support;

use App\Services\Dns\DnsResolver;

/** DNS answers set up by the test: name => CNAME target, name => addresses. */
class FakeDns implements DnsResolver
{
    /** @param array<string, string> $cnames  @param array<string, list<string>> $addresses */
    public function __construct(public array $cnames = [], public array $addresses = []) {}

    public function cnames(string $host): array
    {
        return isset($this->cnames[$host]) ? [$this->cnames[$host]] : [];
    }

    public function addresses(string $host): array
    {
        return $this->addresses[$host] ?? [];
    }
}

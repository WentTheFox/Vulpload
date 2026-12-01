<?php

namespace App\Services;

use App\Models\Domain;
use App\Services\Dns\DnsResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * A domain counts as verified when both of its names, `<host>` (pages and API) and `i.<host>` (files), answer an HTTP
 * request for /.well-known/vulpload-verification.txt with the domain's own token. That is a round trip through the
 * real path (public DNS, whatever proxy sits in front, the web server), so it holds behind Cloudflare or any other
 * proxy, where comparing DNS records would not. Plain http is tried first, because a certificate for a new domain can
 * only be issued once the domain is known; a redirect to https on the same host is followed.
 *
 * The host is chosen by an admin, so the request is not made to private or reserved addresses, never follows a
 * redirect to another host, and reads little. A failing check never withdraws an earlier verification: every URL built
 * from the domain would flip on a transient failure. Repeated failures of the scheduled probes only flag the domain as
 * misconfigured, which refuses new uploads to it (see probe()); removing the domain ends it.
 */
class DomainVerifier
{
    public const PATH = '/.well-known/vulpload-verification.txt';

    private const MAX_REDIRECTS = 4;

    public function __construct(private readonly DnsResolver $dns) {}

    /** @return list<array{name: string, ok: bool, detail: string}> */
    public function checks(Domain $domain): array
    {
        return array_map(fn (string $name) => $this->checkName($name, $domain->verification_token), [$domain->host, $domain->filesHost()]);
    }

    /**
     * A manual check (the admin's "Check DNS" button). A domain that is not verified yet becomes verified when every
     * check passes; a pass also clears a misconfiguration flag at once. A failure only shows its result: it neither
     * withdraws a verification nor counts towards the flag, which is the scheduled probes' decision (see probe()).
     */
    public function verify(Domain $domain): Domain
    {
        $checks = $this->checks($domain);
        $domain->last_check = $checks;
        $domain->last_checked_at = now();
        if (collect($checks)->every(fn ($c) => $c['ok'])) {
            $domain->verified_at ??= now();
            $this->recover($domain);
        }
        $domain->save();

        return $domain;
    }

    /**
     * One scheduled probe of a verified domain. A passing probe resets the failure count and clears the flag; every
     * failing one adds to the count, and the domain is flagged misconfigured when the threshold of consecutive failures
     * is reached. The verification itself stays: URLs keep working, only new uploads to the domain are refused.
     * Returns true when this probe is the one that flagged the domain.
     */
    public function probe(Domain $domain): bool
    {
        $checks = $this->checks($domain);
        $domain->last_check = $checks;
        $domain->last_checked_at = now();

        if (collect($checks)->every(fn ($c) => $c['ok'])) {
            $this->recover($domain);
            $domain->save();

            return false;
        }

        $domain->failed_checks++;
        $newlyFlagged = false;
        if ($domain->failed_checks >= max(1, (int) config('vulpload.domain_failure_threshold')) && ! $domain->isMisconfigured()) {
            $domain->misconfigured_at = now();
            $newlyFlagged = true;
        }
        $domain->save();

        return $newlyFlagged;
    }

    private function recover(Domain $domain): void
    {
        $domain->failed_checks = 0;
        $domain->misconfigured_at = null;
        $domain->notified_at = null; // a later outage is a new one, and gets its own message
    }

    private function checkName(string $name, string $token): array
    {
        $url = 'http://'.$name.self::PATH;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            [$address, $problem] = $this->publicAddress($host);
            if ($problem !== null) {
                return $this->result($name, false, $problem);
            }

            try {
                $request = Http::timeout(5)->connectTimeout(3)->withoutRedirecting()->withHeaders(['User-Agent' => 'Vulpload-DomainCheck']);
                if ($address !== null && defined('CURLOPT_RESOLVE')) {
                    // Connect to the address that was just checked, not to whatever a second lookup says
                    $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["$host:80:$address", "$host:443:$address"]]]);
                }
                $response = $request->get($url);
            } catch (ConnectionException $e) {
                return $this->result($name, false, "$url is not reachable: ".mb_strimwidth(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 120, '…'));
            }

            if ($response->redirect()) {
                $next = $this->absolute($url, (string) $response->header('Location'));
                if (strtolower((string) parse_url($next, PHP_URL_HOST)) !== $name) {
                    return $this->result($name, false, "$url redirects to another host ($next); the domain itself has to answer");
                }
                $url = $next;

                continue;
            }
            if (! $response->successful()) {
                return $this->result($name, false, "$url answered HTTP {$response->status()}; the domain has to reach this instance");
            }

            return hash_equals($token, trim(substr($response->body(), 0, 200)))
                ? $this->result($name, true, 'answers with the domain\'s token ('.parse_url($url, PHP_URL_SCHEME).')')
                : $this->result($name, false, "$url answered, but not with this domain's token: another site is served there");
        }

        return $this->result($name, false, 'too many redirects');
    }

    /** @return array{0: ?string, 1: ?string} the address to connect to (an IPv4 one when there is one) and the problem, if any */
    private function publicAddress(string $host): array
    {
        $addresses = $this->dns->addresses($host);
        if ($addresses === []) {
            return [null, "$host has no address in DNS; point it at this instance"];
        }
        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return [null, "$host resolves to a private or reserved address ($ip), which is never contacted"];
            }
        }
        $v4 = array_values(array_filter($addresses, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));

        return [$v4[0] ?? null, null];
    }

    private function absolute(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);

        return $parts['scheme'].'://'.$parts['host'].(str_starts_with($location, '/') ? $location : self::PATH);
    }

    private function result(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }
}

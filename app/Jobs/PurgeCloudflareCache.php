<?php

namespace App\Jobs;

use App\Models\Domain;
use App\Services\CloudflareClient;
use App\Services\PurgeResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Purges (at most CloudflareClient::MAX_FILES) URLs of one domain from Cloudflare's cache. Runs from the database queue,
 * so Cloudflare being slow or down never touches the request that deleted the image; a failed purge is retried with
 * backoff, a rate limit waits as long as Cloudflare says, and a request Cloudflare rejects (bad token or zone) is not
 * retried: the reason is kept on the domain, where the admin sees it.
 */
class PurgeCloudflareCache implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    /** @param  list<string>  $urls */
    public function __construct(public readonly string $domainId, public readonly array $urls)
    {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600, 7200, 14400];
    }

    public function handle(CloudflareClient $cloudflare): void
    {
        $domain = Domain::find($this->domainId);
        if ($domain === null || ! $domain->hasCloudflare()) {
            return; // removed, or the credentials were taken off, since the image was deleted
        }

        $result = $cloudflare->purgeFiles($domain->cloudflare_zone_id, $domain->cloudflare_api_token, $this->urls);

        if ($result->succeeded()) {
            $domain->forceFill(['cloudflare_last_purged_at' => now(), 'cloudflare_last_error' => null])->save();

            return;
        }

        $domain->forceFill(['cloudflare_last_error' => $result->message])->save();

        match ($result->outcome) {
            PurgeResult::RETRY_LATER => $this->release($result->retryAfter),
            PurgeResult::TRANSIENT => throw new RuntimeException($result->message), // retried with backoff
            default => $this->fail(new RuntimeException($result->message)),
        };
    }
}

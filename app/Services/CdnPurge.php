<?php

namespace App\Services;

use App\Jobs\PurgeCloudflareCache;
use App\Models\Upload;
use Throwable;

/**
 * Collects the public URLs of the uploads deleted during a request and, when the request is over, queues the purges:
 * grouped per domain and split into the batches Cloudflare accepts, so deleting a folder with hundreds of images is a
 * handful of API calls and not hundreds. Only domains with Cloudflare credentials are collected at all.
 */
class CdnPurge
{
    /** @var array<string, array<string, true>> domain id => url => true */
    private array $pending = [];

    private bool $armed = false;

    public function __construct(private readonly Domains $domains) {}

    public function forget(Upload $upload): void
    {
        $host = $this->domains->cdnHost($upload->domain_id);
        if ($host === null) {
            return;
        }

        foreach ($upload->cdnUrls($host) as $url) {
            $this->pending[$upload->domain_id][$url] = true;
        }

        if (! $this->armed) {
            $this->armed = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** Queues what has been collected. Never throws: deleting an image must not depend on the purge. */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->armed = false;

        foreach ($pending as $domainId => $urls) {
            foreach (array_chunk(array_keys($urls), CloudflareClient::MAX_FILES) as $batch) {
                try {
                    PurgeCloudflareCache::dispatch($domainId, $batch);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }
}

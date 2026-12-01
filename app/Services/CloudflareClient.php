<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The one Cloudflare call Vulpload makes: purge cached files by URL (token permission: Zone → Cache Purge → Purge). */
class CloudflareClient
{
    public const API = 'https://api.cloudflare.com/client/v4';

    /** Most URLs one purge-by-URL request accepts (Enterprise zones may send more; raise it there). */
    public const MAX_FILES = 30;

    /** @param  list<string>  $urls  at most MAX_FILES */
    public function purgeFiles(string $zoneId, string $token, array $urls): PurgeResult
    {
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->timeout(10)->connectTimeout(5)
                ->post(self::API."/zones/$zoneId/purge_cache", ['files' => array_values($urls)]);
        } catch (ConnectionException $e) {
            return PurgeResult::transient('Cloudflare could not be reached: '.mb_strimwidth(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160, '…'));
        }

        if ($response->successful() && $response->json('success') === true) {
            return PurgeResult::ok();
        }

        $message = $this->message($response);
        if ($response->status() === 429) {
            return PurgeResult::retryLater((int) $response->header('Retry-After') ?: 60, $message);
        }
        if ($response->serverError()) {
            return PurgeResult::transient($message);
        }

        return PurgeResult::permanent($message);
    }

    private function message(Response $response): string
    {
        $error = $response->json('errors.0');
        $text = is_array($error) ? trim(($error['code'] ?? '').' '.($error['message'] ?? '')) : '';

        return 'Cloudflare answered HTTP '.$response->status().($text !== '' ? ": $text" : '');
    }
}

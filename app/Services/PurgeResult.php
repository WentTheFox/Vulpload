<?php

namespace App\Services;

/** What the Cloudflare purge API said, reduced to what decides the next step. */
final class PurgeResult
{
    public const OK = 'ok';

    /** Rate limited: try again after the given number of seconds. */
    public const RETRY_LATER = 'retry-later';

    /** Cloudflare or the network failed: try again with backoff. */
    public const TRANSIENT = 'transient';

    /** The request itself is wrong (token, zone, ...): trying again changes nothing. */
    public const PERMANENT = 'permanent';

    private function __construct(public readonly string $outcome, public readonly string $message = '', public readonly int $retryAfter = 0) {}

    public static function ok(): self
    {
        return new self(self::OK);
    }

    public static function retryLater(int $seconds, string $message): self
    {
        return new self(self::RETRY_LATER, $message, max(1, $seconds));
    }

    public static function transient(string $message): self
    {
        return new self(self::TRANSIENT, $message);
    }

    public static function permanent(string $message): self
    {
        return new self(self::PERMANENT, $message);
    }

    public function succeeded(): bool
    {
        return $this->outcome === self::OK;
    }
}

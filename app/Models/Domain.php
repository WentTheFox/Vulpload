<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A custom domain an admin added: ONE hostname (`i.example.com`, `files.example.com`, any subdomain; the apex is not needed) that
 * serves the files, the share pages (`/s/<token>`) and the upload API, once it answers with this domain's verification token
 * (see App\Services\DomainVerifier). `aliases` are older names of the same domain (carried over from the time a domain
 * `example.com` served pages on itself and files on `i.example.com`): they are still answered, so old API URLs, delete URLs
 * and links keep working, but nothing generates them any more.
 *
 * @property string $id
 * @property string $host
 * @property list<string>|null $aliases
 * @property string $verification_token
 * @property CarbonInterface|null $verified_at
 * @property CarbonInterface|null $last_checked_at
 * @property array|null $last_check
 * @property string|null $created_by Who added the domain; told when it breaks
 * @property int $failed_checks Consecutive failed probes
 * @property CarbonInterface|null $misconfigured_at Set after enough consecutive failed probes; uploads to the domain are refused while it is
 * @property CarbonInterface|null $notified_at When the owner was told about the current outage (once per outage)
 * @property string|null $cloudflare_zone_id Zone of the file host; with the token, what lets deleted images be purged from Cloudflare's cache
 * @property string|null $cloudflare_api_token Encrypted at rest, never sent to the browser
 * @property CarbonInterface|null $cloudflare_last_purged_at
 * @property string|null $cloudflare_last_error Why the last purge did not work
 */
class Domain extends Model
{
    use HasUuidKey;

    /**
     * The cached domain list (see App\Services\Domains). The cache is shared by every version that runs at the same time
     * (a rolling update, the scheduler): when the shape of what is cached changes, change the suffix, so a new version never
     * reads an entry written by the old one (and the old one keeps its own).
     */
    public const CACHE_KEY = 'vulpload.domains.v3';

    protected $fillable = ['host', 'aliases', 'verification_token', 'created_by', 'verified_at', 'last_checked_at', 'last_check', 'failed_checks', 'misconfigured_at', 'notified_at',
        'cloudflare_zone_id', 'cloudflare_api_token', 'cloudflare_last_purged_at', 'cloudflare_last_error'];

    protected $hidden = ['cloudflare_api_token'];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime', 'last_checked_at' => 'datetime', 'last_check' => 'array', 'aliases' => 'array',
            'misconfigured_at' => 'datetime', 'notified_at' => 'datetime', 'failed_checks' => 'int',
            'cloudflare_api_token' => 'encrypted', 'cloudflare_last_purged_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $domain) => $domain->verification_token ??= Str::random(40));
        $forget = fn () => Cache::forget(self::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Whether deleted images of this domain are purged from Cloudflare's cache. */
    public function hasCloudflare(): bool
    {
        return filled($this->cloudflare_zone_id) && filled($this->cloudflare_api_token);
    }

    public function isMisconfigured(): bool
    {
        return $this->misconfigured_at !== null;
    }

    /** Who to tell when this domain breaks: whoever added it, or every admin when they are gone (or it was carried over). */
    public function owners(): Collection
    {
        $creator = $this->creator;

        return $creator !== null ? new Collection([$creator]) : User::where('is_admin', true)->get();
    }

    /** Whether any folder or upload refers to this domain, so removing it would change URLs. */
    public function isInUse(): bool
    {
        return UploadFolder::where('domain_id', $this->id)->exists() || Upload::where('domain_id', $this->id)->exists();
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /** The names this domain answers to besides its host (see the class comment). */
    public function aliasList(): array
    {
        return array_values(array_filter((array) $this->aliases));
    }
}

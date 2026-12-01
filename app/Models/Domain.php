<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A custom domain an admin added. It serves share pages and the upload API on `host` and files on `i.<host>`, once
 * both names answer with this domain's verification token (see App\Services\DomainVerifier).
 *
 * @property string $id
 * @property string $host
 * @property string $verification_token
 * @property CarbonInterface|null $verified_at
 * @property CarbonInterface|null $last_checked_at
 * @property array|null $last_check
 */
class Domain extends Model
{
    use HasUuidKey;

    public const CACHE_KEY = 'vulpload.domains';

    protected $fillable = ['host', 'verification_token', 'verified_at', 'last_checked_at', 'last_check'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'last_checked_at' => 'datetime', 'last_check' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $domain) => $domain->verification_token ??= Str::random(40));
        $forget = fn () => Cache::forget(self::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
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

    /** The name the files of this domain are served from. */
    public function filesHost(): string
    {
        return 'i.'.$this->host;
    }
}

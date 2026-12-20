<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use App\Services\Domains;
use App\Support\BlindIndex;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $parent_id
 * @property string $name
 * @property bool $disable_thumbnails
 * @property bool $disable_conversion
 * @property bool $protect_uploads Files uploaded into this folder start protected from deletion
 * @property string|null $domain_id Custom domain this folder's files and share link use; null = the default domain
 * @property string|null $share_token Secret of the share link, null while the folder isn't shared
 * @property string|null $share_token_index Blind index of the token, for lookups
 * @property CarbonInterface|null $share_expires_at Last day the share link works
 * @property string $share_lang Language the public page opens in unless the link says otherwise
 */
class UploadFolder extends Model
{
    use HasUuidKey;

    public const SHARE_TOKEN_LENGTH = 48;

    protected $fillable = [
        'user_id', 'parent_id', 'name', 'disable_thumbnails', 'disable_conversion', 'protect_uploads', 'domain_id',
        'share_token', 'share_expires_at', 'share_lang',
    ];

    protected $attributes = [
        'disable_thumbnails' => false,
        'disable_conversion' => false,
        'protect_uploads' => false,
        'share_lang' => 'en',
    ];

    protected $hidden = ['share_token', 'share_token_index'];

    protected function casts(): array
    {
        return [
            'disable_thumbnails' => 'bool',
            'disable_conversion' => 'bool',
            'protect_uploads' => 'bool',
            'share_token' => 'encrypted',
            'share_expires_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (UploadFolder $folder) {
            $folder->share_token_index = BlindIndex::make($folder->share_token);
        });
    }

    public static function makeShareToken(): string
    {
        return Str::random(self::SHARE_TOKEN_LENGTH);
    }

    public static function findByShareToken(string $token): ?self
    {
        $index = BlindIndex::make($token);

        return $index === null ? null : static::where('share_token_index', $index)->first();
    }

    public function isShared(): bool
    {
        return $this->share_token !== null;
    }

    public function isShareExpired(): bool
    {
        return $this->share_expires_at !== null && now()->startOfDay()->gt($this->share_expires_at);
    }

    public function shareUrl(): ?string
    {
        if ($this->share_token === null) {
            return null;
        }

        $path = '/s/'.$this->share_token;
        $host = app(Domains::class)->hostFor($this->effectiveDomainId());
        if ($host === app(Domains::class)->appHost()) {
            return url($path);
        }

        // Same scheme as the current request, but on the folder's custom domain
        return (request()->secure() ? 'https' : 'http').'://'.$host.$path;
    }

    /** The domain the folder's share page and files are served from: its own, else its owner's default; null when neither is usable. */
    public function effectiveDomainId(): ?string
    {
        $domains = app(Domains::class);
        foreach ([$this->domain_id, $this->user?->default_domain_id] as $id) {
            if ($domains->usableId($id) !== null) {
                return $id;
            }
        }

        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(UploadFolder::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(UploadFolder::class, 'parent_id');
    }

    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class, 'folder_id');
    }

    public function uploadKey(): HasOne
    {
        return $this->hasOne(ImageUploadKey::class, 'folder_id');
    }

    /**
     * IDs of this folder and all of its descendants (any depth), computed in memory from an already-loaded
     * collection of the owning user's folders.
     *
     * @param  Collection<int, UploadFolder>  $allUserFolders
     * @return string[]
     */
    public function descendantIdsIncludingSelf(Collection $allUserFolders): array
    {
        $childrenByParent = $allUserFolders->groupBy('parent_id');

        $ids = [$this->id];
        $queue = [$this->id];
        while ($queue) {
            $parentId = array_shift($queue);
            foreach ($childrenByParent->get($parentId, []) as $child) {
                $ids[] = $child->id;
                $queue[] = $child->id;
            }
        }

        return $ids;
    }
}

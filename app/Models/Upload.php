<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use App\Services\CdnPurge;
use App\Services\Domains;
use App\Services\UploadStorage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $uploaded_by
 * @property string|null $folder_id
 * @property string $orig_filename
 * @property string $filename
 * @property string|null $delete_key
 * @property string $extension
 * @property string $mimetype
 * @property int $size Everything stored for this upload, thumbnail and JPEG copy included
 * @property int $additional_size The thumbnail and the JPEG copy
 * @property CarbonInterface|null $uploaded_at
 * @property int|null $width
 * @property int|null $height
 * @property string|null $domain_id Custom domain the file is served from; null = the default domain
 * @property bool $is_protected Protected files cannot be deleted until their protection is cleared
 */
class Upload extends Model
{
    use HasUuidKey;

    public $timestamps = false;

    public const VIDEO_EXTENSIONS = ['webm', 'mp4'];

    protected $fillable = [
        'uploaded_by', 'folder_id', 'orig_filename', 'filename', 'delete_key', 'extension', 'mimetype',
        'size', 'additional_size', 'uploaded_at', 'width', 'height', 'domain_id', 'is_protected',
    ];

    protected $attributes = [
        'is_protected' => false,
    ];

    protected static function booted(): void
    {
        // Protected uploads must never be deleted by any code path, even one added later
        static::deleting(function (Upload $upload) {
            if ($upload->is_protected) {
                throw new \RuntimeException('Protected uploads cannot be deleted.');
            }
        });
        // Every way an upload is deleted (dashboard, delete key, folder) goes through here, so one hook covers them all
        static::deleted(fn (Upload $upload) => app(CdnPurge::class)->forget($upload));
    }

    protected function casts(): array
    {
        return [
            'uploaded_at' => 'datetime',
            'size' => 'int',
            'additional_size' => 'int',
            'is_protected' => 'bool',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(UploadFolder::class, 'folder_id');
    }

    public function generateRandomName(): void
    {
        $this->filename = Str::random(10);
    }

    /**
     * The secret in this file's deletion URL. base64url (not raw base64) since it lives in a URL path segment
     * (DELETE /api/upload/{deleteKey}), where a "/" would break routing.
     */
    public function generateDeleteKey(): void
    {
        $this->delete_key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * The one domain this file is served from, and only from: the domain of its folder when the folder has one, otherwise the
     * domain it was uploaded to (or moved to), otherwise the uploader's default domain. A domain that is no longer verified is
     * skipped; null (the APP_URL host) is what files from before domains existed have, with no default set.
     */
    public function effectiveDomainId(): ?string
    {
        $domains = app(Domains::class);
        foreach ([$this->folder?->domain_id, $this->domain_id, $this->uploader?->default_domain_id] as $id) {
            if ($domains->usableId($id) !== null) {
                return $id;
            }
        }

        return null;
    }

    /** Whether the folder this file is in decides its domain, so it cannot be moved on its own. */
    public function isDomainLocked(): bool
    {
        return app(Domains::class)->usableId($this->folder?->domain_id) !== null;
    }

    public function getHostAttribute(): string
    {
        return app(Domains::class)->imageHost($this->effectiveDomainId());
    }

    public function getOriginalSizeAttribute(): int
    {
        return $this->size - $this->additional_size;
    }

    /** @return array{full: string, jpeg: string, preview: string} */
    public function getFilenames(): array
    {
        return [
            'full' => "{$this->filename}.{$this->extension}",
            'jpeg' => "{$this->filename}.jpg",
            'preview' => "{$this->filename}p.png",
        ];
    }

    public function getPreviewDimensions(): int
    {
        return min($this->width, $this->height, 300);
    }

    /**
     * Whether a generated thumbnail actually exists on disk. Preview generation is skipped per folder and for videos
     * without a readable frame, and folder settings can change after upload, so this checks the filesystem.
     */
    public function hasPreviewFile(): bool
    {
        return app(UploadStorage::class)->exists($this->getFilenames()['preview']);
    }

    /**
     * Every public URL this upload can be fetched (and so cached) under on the file host i.<host>: each of the original, the
     * JPEG copy and the thumbnail, over https and over http (Cloudflare caches by full URL, scheme included).
     *
     * @return list<string>
     */
    public function cdnUrls(string $host): array
    {
        $urls = [];
        foreach (['https', 'http'] as $scheme) {
            foreach ($this->getFilenames() as $filename) {
                $urls[] = "$scheme://$host/$filename";
            }
        }

        return $urls;
    }

    public function isVideo(): bool
    {
        return in_array($this->extension, self::VIDEO_EXTENSIONS, true);
    }

    /** Removes the original and every generated file from disk; the row is left to the caller. */
    public function deleteFiles(): void
    {
        $storage = app(UploadStorage::class);
        foreach ($this->getFilenames() as $filename) {
            $storage->delete($filename);
        }
    }

    public function calculateFileSizes(): void
    {
        $storage = app(UploadStorage::class);
        $names = $this->getFilenames();
        $this->additional_size = $storage->size($names['jpeg']) + $storage->size($names['preview']);
        $this->size = $this->additional_size + $storage->size($names['full']);
    }
}

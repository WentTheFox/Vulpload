<?php

namespace App\Services;

use App\Exceptions\DomainMisconfigured;
use App\Exceptions\NoUploadDomain;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Support\Format;
use Illuminate\Http\UploadedFile;

/** Stores one uploaded file: shared by the key-based API endpoints and the signed-in dashboard. */
class UploadService
{
    public const ALLOWED_MIMES = 'jpg,jpeg,png,gif,bmp,webp,webm,mp4';

    public function __construct(
        private readonly UploadStorage $storage,
        private readonly ImageProcessor $images,
        private readonly Domains $domains,
    ) {}

    public function usedBytes(User $user): int
    {
        return (int) $user->uploads()->sum('size');
    }

    public function quota(): int
    {
        return (int) config('vulpload.upload_quota_bytes');
    }

    public function wouldExceedQuota(User $user, int $incomingBytes): bool
    {
        return $this->usedBytes($user) + $incomingBytes > $this->quota();
    }

    public function quotaMessage(): string
    {
        return 'Uploading this would exceed the '.Format::bytes($this->quota()).' maximum uploadable amount. Delete some files and try again.';
    }

    /**
     * @return array{id: string, full: string, full_png: string|null, full_jpg: string|null, preview: string, delete_url: string}
     */
    public function store(UploadedFile $file, User $user, ?UploadFolder $folder, ?string $domainId = null): array
    {
        // A folder's domain decides; without a folder, the one the caller resolved. No verified domain, no upload.
        $wanted = $folder?->domain_id ?? $domainId;
        if ($this->domains->blocksUploads($wanted)) {
            throw new DomainMisconfigured($this->domains->hostFor($wanted));
        }
        $domainId = $this->domains->usableId($wanted) ?? throw new NoUploadDomain;

        $disableThumbnails = $folder?->disable_thumbnails ?? false;
        $disableConversion = $folder?->disable_conversion ?? false;

        $upload = new Upload;
        $upload->generateRandomName();
        $upload->generateDeleteKey();

        $extension = strtolower($file->getClientOriginalExtension());
        // Video can't be read by the image library at all: it is kept as-is and gets no JPEG copy. Its thumbnail is a
        // frame taken by ffmpeg. GIFs are kept as-is too, to stay animated; everything else becomes a PNG.
        $isVideo = in_array($extension, Upload::VIDEO_EXTENSIONS, true);
        $convertible = $extension !== 'gif' && ! $isVideo && ! $disableConversion;
        if ($convertible) {
            $extension = 'png';
        }

        $upload->uploaded_by = $user->id;
        $upload->folder_id = $folder?->id;
        $upload->extension = $extension;
        $upload->orig_filename = $file->getClientOriginalName();
        $upload->mimetype = $file->getMimeType() ?? 'application/octet-stream';
        $upload->uploaded_at = now();
        $upload->domain_id = $domainId;
        $upload->is_protected = $folder?->protect_uploads ?? false;
        if ($isVideo) {
            $upload->width = $upload->height = null;
        } else {
            [$upload->width, $upload->height] = $this->images->dimensions($file->getPathname());
        }

        $names = $upload->getFilenames();
        $full = $this->storage->path($names['full']);
        $preview = $this->storage->path($names['preview']);

        $file->move($this->storage->directory(), $names['full']);

        if (! $disableThumbnails) {
            if ($isVideo) {
                [$upload->width, $upload->height] = $this->images->createVideoPreview($full, $preview) ?? [null, null];
            } else {
                $this->images->createPreview($full, $upload->getPreviewDimensions(), $preview);
            }
        }
        $hasJpegCopy = ! $disableConversion && ! $isVideo;
        if ($hasJpegCopy) {
            $this->images->createJpegCopy($full, $this->storage->path($names['jpeg']));
        }
        if ($convertible) {
            $this->images->reencodeAsPng($full);
        }

        $upload->calculateFileSizes();
        $upload->save();

        // The JPEG URL is returned when the file is over 500 KB and a JPEG copy exists
        $returned = ($hasJpegCopy && $upload->size > 512000) ? $names['jpeg'] : $names['full'];
        $host = $upload->host;
        $fullUrl = "$host/$returned";

        return [
            'id' => $upload->id,
            'full' => $fullUrl,
            'full_png' => $convertible ? "$host/{$names['full']}" : null,
            'full_jpg' => $hasJpegCopy ? "$host/{$names['jpeg']}" : null,
            'preview' => $this->storage->exists($names['preview']) ? "$host/{$names['preview']}" : $fullUrl,
            'delete_url' => route('uploads.delete', ['deleteKey' => $upload->delete_key]),
        ];
    }
}

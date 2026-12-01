<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Services\ImageProcessor;
use App\Services\UploadStorage;
use Illuminate\Console\Command;

class GenerateVideoPreviews extends Command
{
    protected $signature = 'upload:video-previews {--force : Also replace thumbnails that already exist}';

    protected $description = 'Generate thumbnails (and read the dimensions) for uploaded videos that have none';

    public function handle(UploadStorage $storage, ImageProcessor $images): int
    {
        $made = 0;
        $failed = 0;

        Upload::with('folder')->whereIn('extension', Upload::VIDEO_EXTENSIONS)->each(function (Upload $upload) use ($storage, $images, &$made, &$failed) {
            // Folders can switch thumbnails off; that is respected here as it is on upload
            if ($upload->folder?->disable_thumbnails) {
                return;
            }
            $names = $upload->getFilenames();
            if (! $this->option('force') && $storage->exists($names['preview'])) {
                return;
            }
            if (! $storage->exists($names['full'])) {
                $this->warn("Missing file for upload {$upload->id}");
                $failed++;

                return;
            }

            $size = $images->createVideoPreview($storage->path($names['full']), $storage->path($names['preview']));
            if ($size === null) {
                $this->warn("No frame could be taken from upload {$upload->id}");
                $failed++;

                return;
            }
            [$upload->width, $upload->height] = $size;
            $upload->calculateFileSizes();
            $upload->save();
            $made++;
        });

        $this->info("Generated $made thumbnail(s), $failed failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

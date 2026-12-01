<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Intervention\Image\Colors\Rgb\Color;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Laravel\Facades\Image;

/** Re-encoding, thumbnails and video frames. Works on local file paths. */
class ImageProcessor
{
    public function reencodeAsPng(string $path): void
    {
        Image::decodePath($path)->encode(new PngEncoder)->save($path);
    }

    public function createPreview(string $path, int $dimensions, string $output): void
    {
        Image::decodePath($path)->contain($dimensions, $dimensions, new Color(0, 0, 0, 0))->encode(new PngEncoder)->save($output);
    }

    public function createJpegCopy(string $path, string $output): void
    {
        Image::decodePath($path)->encode(new JpegEncoder)->save($output);
    }

    /** @return array{0: int, 1: int} width, height */
    public function dimensions(string $path): array
    {
        $image = Image::decodePath($path);

        return [$image->width(), $image->height()];
    }

    /**
     * Writes the thumbnail of a video (its first second, or first frame if it is shorter) the same way image
     * thumbnails are made, and returns the video's dimensions. Null when no frame could be taken: ffmpeg is not
     * installed, or the file is not a video it can read. The upload is fine without a thumbnail.
     *
     * @return array{0: int, 1: int}|null width, height
     */
    public function createVideoPreview(string $videoPath, string $output): ?array
    {
        $frame = tempnam(sys_get_temp_dir(), 'vframe');
        unlink($frame);
        $frame .= '.png';
        $result = null;

        try {
            foreach (['1', '0'] as $seek) {
                try {
                    $result = Process::timeout(60)->run([config('vulpload.ffmpeg_binary'), '-v', 'error', '-y', '-ss', $seek, '-i', $videoPath, '-frames:v', '1', $frame]);
                } catch (\Throwable $e) {
                    Log::warning('Could not run ffmpeg for a video preview: '.$e->getMessage());

                    return null;
                }
                if ($result->successful() && is_file($frame) && filesize($frame) > 0) {
                    [$width, $height] = $this->dimensions($frame);
                    $this->createPreview($frame, min($width, $height, 300), $output);

                    return [$width, $height];
                }
            }
            Log::warning("No frame could be taken from $videoPath for a preview: ".($result?->errorOutput() ?? ''));

            return null;
        } finally {
            @unlink($frame);
        }
    }
}

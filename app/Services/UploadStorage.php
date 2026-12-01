<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

/**
 * Everything that touches the uploaded files on disk. The layout is flat and fixed (`{filename}.{ext}`,
 * `{filename}.jpg`, `{filename}p.png`) so existing image URLs keep working.
 */
class UploadStorage
{
    private function disk()
    {
        return Storage::disk('uploads');
    }

    public function directory(): string
    {
        return rtrim($this->disk()->path(''), '/\\');
    }

    public function ensureDirectory(): bool
    {
        $dir = $this->directory();

        return is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir);
    }

    public function path(string $filename): string
    {
        return $this->directory().'/'.$filename;
    }

    public function exists(string $filename): bool
    {
        return is_file($this->path($filename));
    }

    public function size(string $filename): int
    {
        $path = $this->path($filename);
        if (! is_file($path)) {
            return 0;
        }
        $size = filesize($path);

        return $size === false ? 0 : $size;
    }

    public function delete(string $filename): void
    {
        @unlink($this->path($filename));
    }

    /**
     * The largest single file that can be uploaded: what PHP accepts (the smaller of upload_max_filesize and
     * post_max_size, the latter only counting when set), or UPLOAD_MAX_FILE_KB when that is lower still.
     */
    public static function maxFileBytes(): int
    {
        $limits = array_filter([self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')], fn (int $b) => $b > 0);
        if (config('vulpload.upload_max_file_kb')) {
            $limits[] = (int) config('vulpload.upload_max_file_kb') * 1024;
        }

        return $limits ? min($limits) : PHP_INT_MAX;
    }

    /** A php.ini size such as "100M" or "512K" in bytes (0 for unset or unlimited). */
    private static function iniBytes(string $name): int
    {
        $value = trim((string) ini_get($name));
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}

<?php

namespace Tests\Unit;

use App\Services\UploadStorage;
use Tests\TestCase;

class UploadStorageTest extends TestCase
{
    public function test_the_limit_is_what_php_accepts_unless_configured_lower(): void
    {
        config(['vulpload.upload_max_file_kb' => null]);
        $bytes = fn (string $v) => (int) $v * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($v, -1))] ?? 1);
        $php = min(array_filter([$bytes(ini_get('upload_max_filesize')), $bytes(ini_get('post_max_size'))]));
        $this->assertSame($php, UploadStorage::maxFileBytes());

        config(['vulpload.upload_max_file_kb' => 1]);
        $this->assertSame(1024, UploadStorage::maxFileBytes());

        config(['vulpload.upload_max_file_kb' => 999999999]); // can't raise it above PHP's
        $this->assertSame($php, UploadStorage::maxFileBytes());
    }

    public function test_files_live_flat_in_the_uploads_directory(): void
    {
        $storage = app(UploadStorage::class);
        $this->assertTrue($storage->ensureDirectory());
        file_put_contents($storage->path('abc.png'), 'x');

        $this->assertTrue($storage->exists('abc.png'));
        $this->assertSame(1, $storage->size('abc.png'));
        $this->assertSame(0, $storage->size('missing.png'));
        $storage->delete('abc.png');
        $this->assertFalse($storage->exists('abc.png'));
    }
}

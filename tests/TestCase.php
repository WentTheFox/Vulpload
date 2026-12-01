<?php

namespace Tests;

use App\Models\Domain;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private string $uploadsPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        // The built frontend isn't needed to test the server
        $this->withoutVite();

        // Every test gets its own, empty uploads directory
        $this->uploadsPath = sys_get_temp_dir().'/vulpload-test-'.bin2hex(random_bytes(6));
        config([
            'filesystems.disks.uploads.root' => $this->uploadsPath,
        ]);
    }

    /** A verified custom domain (the default domain is the APP_URL host, example.test). */
    protected function customDomain(string $host = 'example.org', bool $verified = true): Domain
    {
        return Domain::create(['host' => $host, 'verified_at' => $verified ? now() : null]);
    }

    protected function tearDown(): void
    {
        if ($this->uploadsPath !== '' && is_dir($this->uploadsPath)) {
            foreach (glob($this->uploadsPath.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->uploadsPath);
        }
        parent::tearDown();
    }
}

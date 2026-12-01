<?php

namespace Tests\Feature;

use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\Domains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DomainsTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create(['name' => 'owner', 'email' => 'owner@example.com', 'password' => 'secret-password']);
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('a.png', 10, 10);
    }

    public function test_urls_use_the_image_host_of_the_chosen_domain(): void
    {
        $key = $this->user()->rootImageUploadKey()->firstOrFail()->upload_key;

        $primary = $this->postJson('/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.test/', $primary['full']);
        $this->assertStringStartsWith('https://i.example.test/', $primary['preview']);

        // The legacy `domain` parameter picks the secondary host
        $secondary = $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $secondary['full']);

        // An unknown domain is ignored rather than trusted
        $other = $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => 'evil.example', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.test/', $other['full']);
    }

    public function test_a_folders_secondary_domain_setting_picks_the_host(): void
    {
        $user = $this->user();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'F', 'secondary_domain' => true]);
        $key = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $key->generateUploadKey();
        $key->save();

        $json = $this->postJson("/api/upload/{$key->upload_key}", ['file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $json['full']);
        $this->assertTrue(Upload::findOrFail($json['id'])->secondary_domain);
    }

    public function test_the_upload_api_and_share_pages_answer_on_both_domains(): void
    {
        $user = $this->user();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Trip', 'secondary_domain' => true]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();

        foreach (['http://example.test', 'http://example.org', 'http://i.example.test'] as $host) {
            $this->postJson("$host/api/upload", ['upload_key' => $key, 'file' => $this->image()])->assertOk();
            $this->get("$host/s/{$folder->share_token}")->assertOk()->assertSee('Trip');
        }
    }

    public function test_share_urls_point_at_the_folders_domain(): void
    {
        $user = $this->user();
        $primary = UploadFolder::create(['user_id' => $user->id, 'name' => 'P']);
        $secondary = UploadFolder::create(['user_id' => $user->id, 'name' => 'S', 'secondary_domain' => true]);
        foreach ([$primary, $secondary] as $folder) {
            $folder->share_token = UploadFolder::makeShareToken();
            $folder->save();
        }

        $this->assertStringStartsWith('http://example.test/s/', $primary->shareUrl());
        $this->assertStringStartsWith('http://example.org/s/', $secondary->shareUrl());
    }

    public function test_the_share_page_only_allows_images_from_itself(): void
    {
        $user = $this->user();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Trip']);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();

        $csp = $this->get($folder->shareUrl())->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("img-src 'self'", $csp);
        $this->assertStringContainsString("img-src 'self';", $csp); // no other image host
    }

    public function test_hosts_outside_the_configured_domains_are_refused(): void
    {
        $domains = app(Domains::class);
        $patterns = $domains->trustedHostPatterns();

        $matches = fn (string $host) => collect($patterns)->contains(fn ($p) => preg_match('{'.$p.'}i', $host) === 1);
        $this->assertTrue($matches('example.test'));
        $this->assertTrue($matches('i.example.org'));
        $this->assertFalse($matches('example.test.evil.example'));
        $this->assertFalse($matches('evil.example'));
    }

    public function test_sign_in_and_the_dashboard_only_exist_on_the_app_host(): void
    {
        $user = $this->user();

        // The app host (APP_URL) offers everything
        $this->get('http://example.test/login')->assertOk();
        $this->actingAs($user)->get('http://example.test/uploads')->assertOk();
        $this->getJson('http://example.test/uploads/list')->assertOk();

        // The secondary domain and the file host only serve public things
        foreach (['http://example.org', 'http://i.example.test', 'http://i.example.org'] as $host) {
            foreach (['/login', '/register', '/forgot-password', '/uploads', '/account'] as $path) {
                $this->get($host.$path)->assertNotFound();
            }
            $this->getJson("$host/uploads/list")->assertNotFound();
            $this->getJson("$host/passkeys/login/options")->assertNotFound();
            $this->postJson("$host/confirm-password", ['password' => 'x'])->assertNotFound();
            $this->get("$host/health")->assertOk();
        }
    }

    public function test_a_separate_primary_domain_is_public_only_too(): void
    {
        config(['app.url' => 'http://app.example.test', 'vulpload.primary_domain' => 'example.test']);
        $user = $this->user();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Trip']);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();

        $this->get('http://app.example.test/login')->assertOk();
        $this->get('http://example.test/login')->assertNotFound();

        // The share link and the files are on the public domain, and it answers there
        $this->assertStringStartsWith('http://example.test/s/', $folder->shareUrl());
        $this->get($folder->shareUrl())->assertOk();
        $this->get('http://app.example.test/s/'.$folder->share_token)->assertOk();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $json = $this->postJson('http://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.test/', $json['full']);
    }
}

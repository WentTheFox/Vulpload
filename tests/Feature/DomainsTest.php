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

    private function sharedFolder(User $user, array $attributes = []): UploadFolder
    {
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Trip', ...$attributes]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();

        return $folder;
    }

    public function test_urls_use_the_file_host_of_the_chosen_domain(): void
    {
        $this->customDomain();
        $key = $this->user()->rootImageUploadKey()->firstOrFail()->upload_key;

        // The default domain is the host of APP_URL
        $default = $this->postJson('/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.test/', $default['full']);
        $this->assertStringStartsWith('https://i.example.test/', $default['preview']);

        // The legacy `domain` parameter picks a verified custom domain
        $custom = $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $custom['full']);
        $this->assertSame(Domains::class, get_class(app(Domains::class)));
        $this->assertNotNull(Upload::findOrFail($custom['id'])->domain_id);

        // Unknown or unverified domains are ignored rather than trusted
        $this->customDomain('pending.example', false);
        foreach (['evil.example', 'pending.example'] as $domain) {
            $other = $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => $domain, 'file' => $this->image()])->assertOk()->json();
            $this->assertStringStartsWith('https://i.example.test/', $other['full']);
        }
    }

    public function test_without_a_domain_parameter_the_file_belongs_to_the_domain_the_request_came_in_on(): void
    {
        $key = $this->user()->rootImageUploadKey()->firstOrFail()->upload_key;
        $this->customDomain();
        $second = $this->customDomain('second.example');

        // Root key in the body, then in the path: both follow the host the request was sent to
        $viaBody = $this->postJson('https://example.org/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $viaBody['full']);
        $viaPath = $this->postJson("https://second.example/api/upload/$key", ['file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.second.example/', $viaPath['full']);
        $this->assertSame($second->id, Upload::findOrFail($viaPath['id'])->domain_id);

        // The default host stays the default domain, and an explicit parameter still wins
        $default = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.test/', $default['full']);
        $explicit = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $explicit['full']);
    }

    public function test_a_folders_domain_picks_the_host(): void
    {
        $user = $this->user();
        $domain = $this->customDomain();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'F', 'domain_id' => $domain->id]);
        $key = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $key->generateUploadKey();
        $key->save();

        $json = $this->postJson("/api/upload/{$key->upload_key}", ['file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.org/', $json['full']);
        $this->assertSame($domain->id, Upload::findOrFail($json['id'])->domain_id);
    }

    public function test_files_fall_back_to_the_default_host_when_their_domain_is_no_longer_verified(): void
    {
        $user = $this->user();
        $domain = $this->customDomain();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'F', 'domain_id' => $domain->id]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();
        $this->assertStringStartsWith('http://example.org/s/', $folder->shareUrl());

        $domain->update(['verified_at' => null]);

        $this->assertStringStartsWith('http://example.test/s/', $folder->fresh()->shareUrl());
    }

    public function test_the_upload_api_and_share_pages_answer_on_every_served_host(): void
    {
        $user = $this->user();
        $this->customDomain();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $folder = $this->sharedFolder($user);

        foreach (['http://example.test', 'http://example.org', 'http://i.example.org'] as $host) {
            $this->postJson("$host/api/upload", ['upload_key' => $key, 'file' => $this->image()])->assertOk();
            $this->get("$host/s/{$folder->share_token}")->assertOk()->assertSee('Trip');
        }
    }

    public function test_share_urls_point_at_the_folders_domain(): void
    {
        $user = $this->user();
        $domain = $this->customDomain();

        $this->assertStringStartsWith('http://example.test/s/', $this->sharedFolder($user)->shareUrl());
        $this->assertStringStartsWith('http://example.org/s/', $this->sharedFolder($user, ['name' => 'S', 'domain_id' => $domain->id])->shareUrl());
    }

    public function test_the_share_page_only_allows_images_from_itself(): void
    {
        $csp = $this->get($this->sharedFolder($this->user())->shareUrl())->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("img-src 'self';", $csp);
    }

    public function test_sign_in_and_the_dashboard_only_exist_on_the_app_host(): void
    {
        $user = $this->user();
        $this->customDomain();

        $this->get('http://example.test/login')->assertOk();
        $this->actingAs($user)->get('http://example.test/uploads')->assertOk();

        foreach (['http://example.org', 'http://i.example.test', 'http://i.example.org'] as $host) {
            foreach (['/login', '/register', '/forgot-password', '/uploads', '/account', '/domains'] as $path) {
                $this->get($host.$path)->assertNotFound();
            }
            $this->getJson("$host/uploads/list")->assertNotFound();
            $this->getJson("$host/domains/data")->assertNotFound();
            $this->getJson("$host/passkeys/login/options")->assertNotFound();
            $this->postJson("$host/confirm-password", ['password' => 'x'])->assertNotFound();
            $this->get("$host/health")->assertOk();
        }
    }

    public function test_the_tls_proxy_may_only_get_certificates_for_names_an_admin_added(): void
    {
        $this->customDomain();
        $this->customDomain('pending.example', false);

        // An unverified domain counts too: its HTTP check may need the https certificate first (the proxy redirects http to it)
        foreach (['example.test', 'i.example.test', 'example.org', 'i.example.org', 'EXAMPLE.ORG', 'pending.example', 'i.pending.example'] as $host) {
            $this->get("/internal/domain-check?domain=$host")->assertOk();
        }
        foreach (['evil.example', 'example.org.evil.example', 'i.i.example.org', ''] as $host) {
            $this->get("/internal/domain-check?domain=$host")->assertNotFound();
        }
    }

    public function test_only_verified_domains_are_trusted_hosts(): void
    {
        $this->customDomain();
        $this->customDomain('pending.example', false);

        $matches = fn (string $host) => collect(app(Domains::class)->trustedHostPatterns())
            ->contains(fn ($p) => preg_match('{'.$p.'}i', $host) === 1);

        foreach (['example.test', 'i.example.test', 'example.org', 'i.example.org'] as $host) {
            $this->assertTrue($matches($host), $host);
        }
        foreach (['pending.example', 'example.test.evil.example', 'evil.example', 'www.example.org'] as $host) {
            $this->assertFalse($matches($host), $host);
        }
    }
}

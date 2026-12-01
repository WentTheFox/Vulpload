<?php

namespace Tests\Feature;

use App\Models\Domain;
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
        $this->uploadDomain();

        return User::create(['name' => 'owner', 'email' => 'owner@example.com', 'password' => 'secret-password']);
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('a.png', 10, 10);
    }

    private function sharedFolder(User $user, array $attributes = []): UploadFolder
    {
        $folder = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Trip', ...$attributes]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();

        return $folder;
    }

    public function test_urls_use_the_file_host_of_the_chosen_domain(): void
    {
        $this->customDomain();
        $key = $this->user()->rootImageUploadKey()->firstOrFail()->upload_key;

        // The `domain` parameter picks a verified custom domain
        $custom = $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://example.org/', $custom['full']);
        $this->assertStringStartsWith('https://example.org/', $custom['preview']);
        $this->assertSame(Domains::class, get_class(app(Domains::class)));
        $this->assertNotNull(Upload::findOrFail($custom['id'])->domain_id);
    }

    public function test_there_is_no_default_domain_so_an_upload_without_a_verified_one_is_refused(): void
    {
        $user = $this->user();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $pending = $this->customDomain('pending.example', false);
        $before = Upload::count();

        // Sent to the APP_URL host (which only hosts the dashboard) with no domain, or naming one that is unknown or unverified
        $this->postJson('/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertStatus(422)->assertJsonPath('message', __('uploads.no-domain'));
        foreach (['evil.example', 'pending.example'] as $domain) {
            $this->postJson('/api/upload', ['upload_key' => $key, 'domain' => $domain, 'file' => $this->image()])->assertStatus(422);
        }

        // A folder without a domain, or on one that is not verified, takes no files either, and its key cannot get around that
        foreach ([null, $pending->id] as $domainId) {
            $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'F'.($domainId ?? 'none'), 'domain_id' => $domainId]);
            $folderKey = ImageUploadKey::create(['user_id' => $user->id, 'folder_id' => $folder->id, 'upload_key' => 'key-'.bin2hex(random_bytes(8))])->upload_key;
            $this->postJson("/api/upload/$folderKey", ['file' => $this->image()])->assertStatus(422);
        }
        $this->assertSame($before, Upload::count());
    }

    public function test_the_accounts_default_domain_serves_uploads_that_name_no_domain(): void
    {
        $user = $this->user();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $default = $this->customDomain();
        $other = $this->customDomain('other.example');
        $pending = $this->customDomain('pending.example', false);

        // Only a verified domain can be the default
        $this->actingAs($user)->putJson('/account/default-domain', ['domain_id' => $pending->id])->assertStatus(422);
        $this->actingAs($user)->putJson('/account/default-domain', ['domain_id' => $default->id])->assertOk()->assertJsonPath('default_domain_id', $default->id);

        // The app's own base URL, with or without a domain it cannot use, falls back to the default
        $viaBody = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://example.org/', $viaBody['full']);
        $unknown = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'domain' => 'evil.example', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://example.org/', $unknown['full']);
        $viaPath = $this->postJson("https://example.test/api/upload/$key", ['file' => $this->image()])->assertOk()->json();
        $this->assertSame($default->id, Upload::findOrFail($viaPath['id'])->domain_id);

        // Naming a domain, or sending the request to one, still wins
        $named = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'domain' => 'other.example', 'file' => $this->image()])->assertOk()->json();
        $this->assertSame($other->id, Upload::findOrFail($named['id'])->domain_id);
        $sentTo = $this->postJson('https://other.example/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertSame($other->id, Upload::findOrFail($sentTo['id'])->domain_id);

        // Clearing it brings the refusal back; so does a default that is no longer verified
        $this->actingAs($user)->putJson('https://example.test/account/default-domain', ['domain_id' => null])->assertOk();
        $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertStatus(422);
        $user->update(['default_domain_id' => $default->id]);
        $default->update(['verified_at' => null]);
        $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertStatus(422);
    }

    public function test_removing_the_default_domain_clears_the_preference(): void
    {
        $user = $this->user();
        $domain = $this->customDomain();
        $user->update(['default_domain_id' => $domain->id]);

        $domain->delete();

        $this->assertNull($user->fresh()->default_domain_id);
    }

    public function test_without_a_domain_parameter_the_file_belongs_to_the_domain_the_request_came_in_on(): void
    {
        $key = $this->user()->rootImageUploadKey()->firstOrFail()->upload_key;
        $this->customDomain();
        $second = $this->customDomain('second.example');

        // Root key in the body, then in the path: both follow the host the request was sent to
        $viaBody = $this->postJson('https://example.org/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://example.org/', $viaBody['full']);
        $viaPath = $this->postJson("https://second.example/api/upload/$key", ['file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://second.example/', $viaPath['full']);
        $this->assertSame($second->id, Upload::findOrFail($viaPath['id'])->domain_id);

        // The APP_URL host is no domain for files, and an explicit parameter still wins
        $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertStatus(422);
        $explicit = $this->postJson('https://example.test/api/upload', ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://example.org/', $explicit['full']);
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
        $this->assertStringStartsWith('https://example.org/', $json['full']);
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

        foreach (['http://example.test', 'http://example.org', 'http://files.example'] as $host) {
            // The API serves files from the domain it is called on, so the dashboard host (no domain of its own) has to name one
            $this->postJson("$host/api/upload", ['upload_key' => $key, 'domain' => 'example.org', 'file' => $this->image()])->assertOk();
        }
        // A shared folder's page answers on its own domain only
        $this->get("http://files.example/s/{$folder->share_token}")->assertOk()->assertSee('Trip');
        foreach (['http://example.test', 'http://example.org'] as $host) {
            $this->get("$host/s/{$folder->share_token}")->assertNotFound();
        }
    }

    public function test_share_urls_point_at_the_folders_domain(): void
    {
        $user = $this->user();
        $domain = $this->customDomain();

        // A folder without a domain still has a link on the APP_URL host (it can't take files, but an old share keeps working)
        $this->assertStringStartsWith('http://example.test/s/', $this->sharedFolder($user, ['domain_id' => null])->shareUrl());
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
        $this->customDomain('i.files.example'); // a domain that is an i.* hostname is a domain like any other

        $this->get('http://example.test/login')->assertOk();
        $this->actingAs($user)->get('http://example.test/uploads')->assertOk();

        foreach (['http://example.org', 'http://i.files.example'] as $host) {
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
        foreach (['example.test', 'example.org', 'EXAMPLE.ORG', 'pending.example'] as $host) {
            $this->get("/internal/domain-check?domain=$host")->assertOk();
        }
        // A domain is its own hostname: nothing is derived from it (no `i.` names), and the dashboard host has no files host either
        foreach (['evil.example', 'example.org.evil.example', 'i.example.org', 'i.example.test', 'i.pending.example', ''] as $host) {
            $this->get("/internal/domain-check?domain=$host")->assertNotFound();
        }
    }

    public function test_a_domain_is_one_hostname_and_its_aliases_are_older_names_of_the_same_domain(): void
    {
        $user = $this->user();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $domain = Domain::create(['host' => 'i.example.com', 'aliases' => ['Example.com'], 'verified_at' => now()]);
        $domains = app(Domains::class);

        // Both names lead to the domain: the alias is answered and trusted, never generated
        $this->assertSame($domain->id, $domains->idForHost('i.example.com'));
        $this->assertSame($domain->id, $domains->idForHost('EXAMPLE.com'));
        $this->assertNull($domains->idForHost('www.example.com'));
        $this->assertTrue($domains->isServedHost('example.com'));
        $this->assertTrue($domains->isKnownHost('example.com'));
        $this->assertTrue(collect($domains->trustedHostPatterns())->contains(fn ($p) => preg_match('{'.$p.'}', 'example.com') === 1));

        // An upload sent to the alias (an old ShareX config) lands on the domain and gets URLs on its hostname
        $json = $this->postJson('https://example.com/api/upload', ['upload_key' => $key, 'file' => $this->image()])->assertOk()->json();
        $this->assertStringStartsWith('https://i.example.com/', $json['full']);
        $this->assertSame($domain->id, Upload::findOrFail($json['id'])->domain_id);
        // ... and the delete URL it returned, on the alias, still works
        $this->deleteJson($json['delete_url'])->assertOk();
        $this->assertNull(Upload::find($json['id']));
    }

    public function test_only_verified_domains_are_trusted_hosts(): void
    {
        $this->customDomain();
        $this->customDomain('pending.example', false);

        $matches = fn (string $host) => collect(app(Domains::class)->trustedHostPatterns())
            ->contains(fn ($p) => preg_match('{'.$p.'}i', $host) === 1);

        foreach (['example.test', 'example.org'] as $host) {
            $this->assertTrue($matches($host), $host);
        }
        foreach (['i.example.test', 'i.example.org', 'pending.example', 'example.test.evil.example', 'evil.example', 'www.example.org'] as $host) {
            $this->assertFalse($matches($host), $host);
        }
    }

    public function test_an_unknown_host_gets_a_400_on_every_path_never_a_500(): void
    {
        $user = $this->user();
        $folder = $this->sharedFolder($user);

        // A share page of a real folder and a path that renders the "gone" page, on a name that is not ours
        foreach (["/s/{$folder->share_token}", '/s/does-not-exist', '/login', '/api/upload', '/uploads', '/nope.png'] as $path) {
            $this->call('GET', "http://stranger.example$path")->assertStatus(400);
        }
        $this->call('POST', 'http://stranger.example/api/upload', [])->assertStatus(400);
        // The same paths on our own hosts are not affected
        $this->get("http://files.example/s/{$folder->share_token}")->assertOk();
        $this->get('http://example.test/s/does-not-exist')->assertNotFound();
        // `i.<dashboard host>` is not a name of ours either (nothing is derived from a host any more)
        $this->get('http://i.example.test/login')->assertStatus(400);
    }
}

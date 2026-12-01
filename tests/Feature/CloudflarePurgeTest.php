<?php

namespace Tests\Feature;

use App\Jobs\PurgeCloudflareCache;
use App\Models\Domain;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\CdnPurge;
use App\Services\CloudflareClient;
use App\Services\Domains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CloudflarePurgeTest extends TestCase
{
    use RefreshDatabase;

    private const ZONE = '0123456789abcdef0123456789abcdef';

    private const TOKEN = 'cf-token-that-must-stay-secret';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'secret-password']);
    }

    private function cloudflareDomain(string $host = 'shop.example.com'): Domain
    {
        $domain = $this->customDomain($host);
        $domain->update(['cloudflare_zone_id' => self::ZONE, 'cloudflare_api_token' => self::TOKEN]);

        return $domain;
    }

    private function upload(?Domain $domain, ?UploadFolder $folder = null, ?string $filename = null): Upload
    {
        return Upload::create([
            'uploaded_by' => $this->user->id, 'folder_id' => $folder?->id, 'orig_filename' => 'a.png', 'filename' => $filename ?? Str::random(10),
            'delete_key' => Str::random(24), 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 10, 'uploaded_at' => now(), 'domain_id' => $domain?->id,
        ]);
    }

    /** @return list<string> */
    private function expectedUrls(string $host, string $filename): array
    {
        return [
            "https://i.$host/$filename.png", "https://i.$host/$filename.jpg", "https://i.$host/{$filename}p.png",
            "http://i.$host/$filename.png", "http://i.$host/$filename.jpg", "http://i.$host/{$filename}p.png",
        ];
    }

    /** @return list<PurgeCloudflareCache> */
    private function pushedJobs(): array
    {
        return Queue::pushed(PurgeCloudflareCache::class)->all();
    }

    public function test_an_upload_has_six_public_urls_on_its_file_host(): void
    {
        $upload = $this->upload($this->cloudflareDomain(), filename: 'AbCdEfGhIj');

        $this->assertSame($this->expectedUrls('shop.example.com', 'AbCdEfGhIj'), $upload->cdnUrls('shop.example.com'));
    }

    public function test_deleting_through_the_api_purges_the_files_of_that_upload(): void
    {
        Queue::fake();
        $upload = $this->upload($this->cloudflareDomain(), filename: 'AbCdEfGhIj');

        $this->deleteJson("/api/upload/{$upload->delete_key}")->assertOk();

        $this->assertNull(Upload::find($upload->id));
        $jobs = $this->pushedJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame($upload->domain_id, $jobs[0]->domainId);
        $this->assertEqualsCanonicalizing($this->expectedUrls('shop.example.com', 'AbCdEfGhIj'), $jobs[0]->urls);
    }

    public function test_deleting_from_the_dashboard_purges_every_selected_upload(): void
    {
        Queue::fake();
        $domain = $this->cloudflareDomain();
        $one = $this->upload($domain, filename: 'AAAAAAAAAA');
        $two = $this->upload($domain, filename: 'BBBBBBBBBB');
        $kept = $this->upload($domain, filename: 'CCCCCCCCCC');

        $this->actingAs($this->user)->postJson('/uploads/wipe', ['ids' => [$one->id, $two->id]])->assertOk();

        $urls = collect($this->pushedJobs())->flatMap->urls->all();
        $this->assertEqualsCanonicalizing([...$this->expectedUrls('shop.example.com', 'AAAAAAAAAA'), ...$this->expectedUrls('shop.example.com', 'BBBBBBBBBB')], $urls);
        $this->assertNotNull(Upload::find($kept->id));
    }

    public function test_deleting_a_folder_purges_in_batches_of_thirty(): void
    {
        Queue::fake();
        $domain = $this->cloudflareDomain();
        $folder = UploadFolder::create(['user_id' => $this->user->id, 'name' => 'Big', 'domain_id' => $domain->id]);
        $names = [];
        foreach (range(1, 20) as $i) {
            $names[] = $name = 'file'.str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            $this->upload($domain, $folder, $name);
        }

        $this->actingAs($this->user)->deleteJson("/uploads/folders/{$folder->id}")->assertOk();

        $jobs = $this->pushedJobs();
        $this->assertCount(4, $jobs, '20 uploads x 6 URLs = 120 URLs = 4 requests');
        foreach ($jobs as $job) {
            $this->assertLessThanOrEqual(CloudflareClient::MAX_FILES, count($job->urls));
            $this->assertSame($domain->id, $job->domainId);
        }
        $all = collect($jobs)->flatMap->urls;
        $this->assertCount(120, $all->unique());
        $this->assertEqualsCanonicalizing(collect($names)->flatMap(fn ($n) => $this->expectedUrls('shop.example.com', $n))->all(), $all->all());
    }

    public function test_each_domain_is_purged_in_its_own_zone_and_only_if_it_has_credentials(): void
    {
        Queue::fake();
        $one = $this->cloudflareDomain('one.example.com');
        $two = $this->cloudflareDomain('two.example.com');
        $plain = $this->customDomain('plain.example.com');
        $uploads = [$this->upload($one, filename: 'OneOneOne1'), $this->upload($two, filename: 'TwoTwoTwo2'), $this->upload($plain, filename: 'PlainPlain'), $this->upload(null, filename: 'NoDomain00')];

        $this->actingAs($this->user)->postJson('/uploads/wipe', ['ids' => array_map(fn ($u) => $u->id, $uploads)])->assertOk();

        $byDomain = collect($this->pushedJobs())->groupBy('domainId')->map(fn ($jobs) => $jobs->flatMap->urls->all());
        $this->assertEqualsCanonicalizing([$one->id, $two->id], $byDomain->keys()->all());
        $this->assertEqualsCanonicalizing($this->expectedUrls('one.example.com', 'OneOneOne1'), $byDomain[$one->id]);
        $this->assertEqualsCanonicalizing($this->expectedUrls('two.example.com', 'TwoTwoTwo2'), $byDomain[$two->id]);
    }

    public function test_nothing_is_queued_without_credentials(): void
    {
        Queue::fake();
        $upload = $this->upload($this->customDomain());

        $this->deleteJson("/api/upload/{$upload->delete_key}")->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_a_cloudflare_failure_never_fails_the_deletion(): void
    {
        // The sync queue runs the job inside the request, so this is the harshest case
        config(['queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['success' => false], 500)]);
        $upload = $this->upload($this->cloudflareDomain());

        $this->deleteJson("/api/upload/{$upload->delete_key}")->assertOk();

        $this->assertNull(Upload::find($upload->id));
    }

    public function test_a_purge_is_queued_only_after_the_request_is_over(): void
    {
        Queue::fake();
        $this->upload($this->cloudflareDomain(), filename: 'AbCdEfGhIj')->delete();

        Queue::assertNothingPushed(); // collected, not sent yet
        app(CdnPurge::class)->flush();
        Queue::assertPushed(PurgeCloudflareCache::class, 1);
        app(CdnPurge::class)->flush();
        Queue::assertPushed(PurgeCloudflareCache::class, 1); // and not twice
    }

    // ---- the job

    private function job(Domain $domain, array $urls = ['https://i.shop.example.com/a.png']): PurgeCloudflareCache
    {
        $job = new PurgeCloudflareCache($domain->id, $urls);
        $job->withFakeQueueInteractions();

        return $job;
    }

    public function test_the_job_calls_the_purge_api_and_remembers_it(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'errors' => []])]);
        $domain = $this->cloudflareDomain();
        $domain->update(['cloudflare_last_error' => 'an old problem']);
        $urls = $this->expectedUrls('shop.example.com', 'AbCdEfGhIj');

        $this->job($domain, $urls)->handle(app(CloudflareClient::class));

        Http::assertSent(fn ($request) => $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.self::ZONE.'/purge_cache'
            && $request->method() === 'POST'
            && $request->header('Authorization') === ['Bearer '.self::TOKEN]
            && $request->data() === ['files' => $urls]);
        $domain->refresh();
        $this->assertNotNull($domain->cloudflare_last_purged_at);
        $this->assertNull($domain->cloudflare_last_error);
    }

    public function test_a_rate_limit_is_waited_out(): void
    {
        Http::fake(['*' => Http::response(['success' => false], 429, ['Retry-After' => '17'])]);
        $domain = $this->cloudflareDomain();
        $job = $this->job($domain);

        $job->handle(app(CloudflareClient::class));

        $job->assertReleased(17);
        $this->assertStringContainsString('429', $domain->refresh()->cloudflare_last_error);
    }

    public function test_a_server_error_or_a_lost_connection_is_retried(): void
    {
        $domain = $this->cloudflareDomain();

        Http::fake(['*' => Http::response('', 502)]);
        try {
            $this->job($domain)->handle(app(CloudflareClient::class));
            $this->fail('A 502 has to make the job fail so that the queue retries it');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('502', $e->getMessage());
        }
        $this->assertStringContainsString('502', $domain->refresh()->cloudflare_last_error);

        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: timed out')]);
        $this->expectException(\RuntimeException::class);
        $this->job($domain)->handle(app(CloudflareClient::class));
    }

    public function test_a_rejected_request_is_not_retried_and_says_why(): void
    {
        Http::fake(['*' => Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]], 403)]);
        $domain = $this->cloudflareDomain();
        $job = $this->job($domain);

        $job->handle(app(CloudflareClient::class));

        $job->assertFailed();
        $job->assertNotReleased();
        $this->assertSame('Cloudflare answered HTTP 403: 10000 Authentication error', $domain->refresh()->cloudflare_last_error);
    }

    public function test_the_job_does_nothing_for_a_domain_that_lost_its_credentials_or_is_gone(): void
    {
        Http::fake();
        $domain = $this->cloudflareDomain();
        $job = $this->job($domain);
        $domain->update(['cloudflare_zone_id' => null, 'cloudflare_api_token' => null]);
        $job->handle(app(CloudflareClient::class));

        $missing = $this->job($this->cloudflareDomain('other.example.com'));
        Domain::where('host', 'other.example.com')->delete();
        $missing->handle(app(CloudflareClient::class));

        Http::assertNothingSent();
    }

    public function test_it_retries_for_a_good_while_with_growing_pauses(): void
    {
        $job = new PurgeCloudflareCache('x', []);

        $this->assertSame(8, $job->tries);
        $this->assertSame($job->backoff(), collect($job->backoff())->sort()->values()->all());
        $this->assertGreaterThanOrEqual(3600, max($job->backoff()));
    }

    // ---- storage of the credentials

    public function test_the_token_is_encrypted_at_rest_and_never_serialised(): void
    {
        $domain = $this->cloudflareDomain();

        $raw = DB::table('domains')->where('id', $domain->id)->value('cloudflare_api_token');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw);
        $this->assertSame(self::TOKEN, $domain->fresh()->cloudflare_api_token);
        $this->assertStringNotContainsString(self::TOKEN, $domain->fresh()->toJson());
    }

    public function test_credentials_take_effect_at_once_despite_the_domain_cache(): void
    {
        $domain = $this->customDomain();
        $domains = app(Domains::class);
        $this->assertNull($domains->cdnHost($domain->id));

        $domain->update(['cloudflare_zone_id' => self::ZONE, 'cloudflare_api_token' => self::TOKEN]);
        $this->assertSame('example.org', $domains->cdnHost($domain->id));

        $domain->update(['cloudflare_zone_id' => null]);
        $this->assertNull($domains->cdnHost($domain->id));
        $this->assertNull($domains->cdnHost(null));
        $this->assertNull($domains->cdnHost('unknown'));
    }
}

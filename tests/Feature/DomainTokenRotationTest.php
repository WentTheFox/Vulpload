<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\Dns\DnsResolver;
use App\Services\DomainVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDns;
use Tests\TestCase;

/** The domain's token is replaced before every check, and nothing between this instance and the verifier may serve an old one. */
class DomainTokenRotationTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DnsResolver::class, new FakeDns(addresses: ['shop.example.com' => ['203.0.113.7'], 'i.shop.example.com' => ['203.0.113.7']]));
        $this->domain = Domain::create(['host' => 'shop.example.com']);
    }

    /** What the network answers to the verifier right now; swapped between checks (a second Http::fake would not replace the first). */
    private $answer;

    protected function tearDown(): void
    {
        $this->answer = null;
        parent::tearDown();
    }

    private function respondWith(callable $answer): void
    {
        $first = $this->answer === null;
        $this->answer = $answer;
        if ($first) {
            Http::fake(fn ($request) => ($this->answer)($request));
        }
    }

    /** Both names answer with whatever the domain's token is when the request arrives (an instance that behaves). */
    private function liveAnswers(array $headers = []): void
    {
        $this->respondWith(fn () => Http::response(Domain::find($this->domain->id)->verification_token, 200, $headers));
    }

    private function verify(): array
    {
        return app(DomainVerifier::class)->verify($this->domain->refresh())->last_check;
    }

    public function test_every_check_replaces_the_token(): void
    {
        $this->liveAnswers();
        $seen = [$this->domain->verification_token];

        foreach (range(1, 3) as $_) {
            $this->assertTrue(collect($this->verify())->every(fn ($c) => $c['ok']));
            $seen[] = $this->domain->refresh()->verification_token;
        }
        app(DomainVerifier::class)->probe($this->domain->refresh());
        $seen[] = $this->domain->refresh()->verification_token;

        $this->assertCount(5, array_unique($seen), 'the token is new after each check and each probe');
        foreach ($seen as $token) {
            $this->assertSame(40, strlen($token));
        }
    }

    public function test_an_answer_with_the_token_of_an_earlier_check_does_not_verify(): void
    {
        $this->liveAnswers();
        $this->verify();
        $old = $this->domain->refresh()->verification_token;
        $this->assertNotNull($this->domain->verified_at);

        // From now on something keeps serving the old file
        $this->respondWith(fn () => Http::response($old));
        $checks = $this->verify();

        $this->assertFalse($checks[0]['ok']);
        $this->assertFalse($checks[1]['ok']);
        $this->assertStringContainsString("not with this domain's token", $checks[0]['detail']);
    }

    public function test_an_old_answer_that_came_from_a_cache_is_called_that(): void
    {
        $stale = $this->domain->verification_token;

        foreach ([['Age' => '3600'], ['CF-Cache-Status' => 'HIT'], ['X-Cache' => 'Hit from cloudfront']] as $headers) {
            $this->respondWith(fn () => Http::response($stale, 200, $headers));
            $checks = $this->verify();

            $this->assertFalse($checks[0]['ok']);
            $this->assertStringContainsString('from a cache', $checks[0]['detail']);
            $this->assertStringContainsString('must not cache /.well-known/vulpload-verification.txt', $checks[0]['detail']);
        }
    }

    public function test_the_verifier_asks_no_cache_and_never_the_same_url_twice(): void
    {
        $this->liveAnswers();
        $this->verify();
        $this->verify();

        $queries = [];
        Http::assertSent(function (Request $request) use (&$queries) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $queries[] = $query['nocache'] ?? null;

            return str_contains($request['Cache-Control'][0] ?? $request->header('Cache-Control')[0] ?? '', 'no-cache')
                && ($request->header('Pragma')[0] ?? '') === 'no-cache';
        });
        $this->assertCount(4, $queries);
        $this->assertCount(4, array_unique(array_filter($queries)), 'a different query on every request, so no cache has an entry for it');
    }

    public function test_the_answer_of_the_instance_is_never_cacheable(): void
    {
        $response = $this->call('GET', 'http://shop.example.com/.well-known/vulpload-verification.txt')->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        foreach (['no-store', 'no-cache', 'must-revalidate', 'max-age=0', 'private'] as $directive) {
            $this->assertStringContainsString($directive, $cacheControl);
        }
        $response->assertHeader('Pragma', 'no-cache')->assertHeader('Expires', '0')
            ->assertHeader('CDN-Cache-Control', 'no-store')->assertHeader('Surrogate-Control', 'no-store');
        $this->assertNull($response->headers->get('ETag'));
        $this->assertNull($response->headers->get('Last-Modified'));
    }

    public function test_the_served_token_is_the_current_one_after_a_check(): void
    {
        $this->liveAnswers();
        $this->verify();
        $current = $this->domain->refresh()->verification_token;

        $this->call('GET', 'http://shop.example.com/.well-known/vulpload-verification.txt')->assertSeeText($current);
        $this->call('GET', 'http://i.shop.example.com/.well-known/vulpload-verification.txt')->assertSeeText($current);
    }

    public function test_two_checks_of_one_domain_do_not_run_at_once(): void
    {
        config(['vulpload.domain_check_wait' => 0]);
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-password', 'is_admin' => true]);
        $this->liveAnswers();
        $before = $this->domain->verification_token;

        $lock = Cache::lock('vulpload:domain-check:'.$this->domain->id, 60);
        $this->assertTrue($lock->get());
        $this->actingAs($admin)->postJson("/domains/{$this->domain->id}/verify")
            ->assertStatus(422)->assertJsonPath('message', __('domains.check-running'));
        $this->assertSame($before, $this->domain->refresh()->verification_token, 'the running check keeps its token');
        $lock->release();

        $this->postJson("/domains/{$this->domain->id}/verify")->assertOk()->assertJsonPath('verified', true);
    }
}

<?php

namespace Tests\Unit;

use App\Http\Middleware\TrustHosts;
use App\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TrustHostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tls_proxys_question_is_let_through_under_any_host(): void
    {
        $request = Request::create('http://fpm:8080/internal/domain-check?domain=example.org');

        $response = app(TrustHosts::class)->handle($request, fn () => new Response('through'));

        $this->assertSame('through', $response->getContent());
    }

    public function test_the_verification_file_is_let_through_under_any_host(): void
    {
        $request = Request::create('http://not-added-yet.example/.well-known/vulpload-verification.txt');

        $response = app(TrustHosts::class)->handle($request, fn () => new Response('through'));

        $this->assertSame('through', $response->getContent());
    }

    public function test_the_trusted_hosts_are_the_app_host_alone_without_domains(): void
    {
        $this->assertSame(['^example\.test$'], app(TrustHosts::class)->hosts());
    }

    public function test_an_unknown_host_is_refused_with_a_plain_400_before_anything_is_rendered(): void
    {
        foreach (['http://stranger.example/s/x', 'http://stranger.example/', 'http://i.example.test/s/x', 'http://example.test.evil.example/login'] as $url) {
            $response = app(TrustHosts::class)->handle(Request::create($url), fn () => new Response('through'));

            $this->assertSame(400, $response->getStatusCode(), $url);
            $this->assertSame('Bad Request', $response->getContent());
            $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
        }
        // The dashboard host and a verified domain (or its alias) pass
        $this->customDomain('i.example.org');
        Domain::where('host', 'i.example.org')->update(['aliases' => json_encode(['example.org'])]);
        Cache::forget(Domain::CACHE_KEY);
        foreach (['http://example.test/login', 'http://i.example.org/s/x', 'http://example.org/api/upload', 'http://EXAMPLE.test/x'] as $url) {
            $response = app(TrustHosts::class)->handle(Request::create($url), fn () => new Response('through'));
            $this->assertSame('through', $response->getContent(), $url);
        }
    }
}

<?php

namespace Tests\Unit;

use App\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Tests\TestCase;

class TrustHostsTest extends TestCase
{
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

    public function test_the_trusted_hosts_are_the_app_host_and_its_files_host(): void
    {
        $this->assertSame(['^(i\.)?example\.test$'], app(TrustHosts::class)->hosts());
    }
}

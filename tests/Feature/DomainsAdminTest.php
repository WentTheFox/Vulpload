<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\Dns\DnsResolver;
use App\Services\Domains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDns;
use Tests\TestCase;

class DomainsAdminTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $admin): User
    {
        return User::create(['name' => 'U', 'email' => ($admin ? 'admin' : 'user').'@example.com', 'password' => 'secret-password', 'is_admin' => $admin]);
    }

    private function dns(FakeDns $dns): FakeDns
    {
        $this->app->instance(DnsResolver::class, $dns);

        return $dns;
    }

    public function test_only_admins_manage_domains(): void
    {
        $this->getJson('/domains/data')->assertUnauthorized();

        $this->actingAs($this->user(false));
        $this->getJson('/domains/data')->assertForbidden();
        $this->postJson('/domains', ['host' => 'files.example.com'])->assertForbidden();
        $this->get('/domains')->assertForbidden();
        $this->assertSame(0, Domain::count());

        $this->actingAs($this->user(true));
        $this->get('/domains')->assertOk();
        $this->getJson('/domains/data')->assertOk()->assertJsonPath('target', 'example.test');
    }

    public function test_adding_a_domain_validates_and_normalises_the_host(): void
    {
        $this->actingAs($this->user(true));

        $this->postJson('/domains', ['host' => ' Files.Example.COM '])->assertOk()->assertJsonPath('host', 'files.example.com')->assertJsonPath('verified', false);

        foreach (['files.example.com', 'example.test', 'https://files.example.net', 'files.example.net/path', 'files.example.net:8080', '*.example.net', 'localhost', 'under_score.example.net', ''] as $bad) {
            $this->postJson('/domains', ['host' => $bad])->assertStatus(422);
        }
        $this->assertSame(1, Domain::count());

        // A hostname that starts with `i.` is just a hostname (the usual one: the apex is not needed), but a name that is already
        // another domain's alias is taken
        $this->postJson('/domains', ['host' => 'i.files.example.net'])->assertOk()->assertJsonPath('host', 'i.files.example.net');
        Domain::create(['host' => 'i.legacy.example', 'aliases' => ['legacy.example']]);
        $this->postJson('/domains', ['host' => 'legacy.example'])->assertStatus(422);
        $this->assertSame(3, Domain::count());
    }

    /** Public addresses for the names of a domain, as the resolver would answer. */
    private function publicDns(string ...$names): FakeDns
    {
        return $this->dns(new FakeDns([], array_fill_keys($names, ['93.184.216.34'])));
    }

    /** What the outside world answers to the verifier, by URL (anything else: 404). Calling it again replaces the answers. */
    private array $answers = [];

    private function fakeAnswers(array $answers): void
    {
        $this->answers = $answers;
        // Matched without the cache-busting query; an answer can be a closure, to be built when the request arrives
        // (the domain's token is replaced by every check, so it has to be read then)
        Http::fake(function ($request) {
            $answer = $this->answers[strtok($request->url(), '?')] ?? null;

            return is_callable($answer) ? $answer($request) : ($answer ?? Http::response('', 404));
        });
    }

    public function test_a_domain_is_verified_when_its_hostname_answers_with_its_token(): void
    {
        $this->actingAs($this->user(true));
        $id = $this->postJson('/domains', ['host' => 'i.example.com'])->json('id');
        $token = fn () => Http::response(Domain::findOrFail($id)->verification_token."\n"); // a trailing newline is fine
        $this->publicDns('i.example.com');
        $path = '/.well-known/vulpload-verification.txt';

        // Nothing answers yet: one name is checked, and only that one (the apex does not matter)
        $this->fakeAnswers([]);
        $result = $this->postJson("/domains/$id/verify")->assertOk()->assertJsonPath('verified', false)->json();
        $this->assertCount(1, $result['checks']);
        $this->assertSame('i.example.com', $result['checks'][0]['name']);
        $this->assertStringContainsString('HTTP 404', $result['checks'][0]['detail']);

        $this->fakeAnswers(['http://i.example.com'.$path => $token]);
        $this->postJson("/domains/$id/verify")->assertJsonPath('verified', true);
        $this->assertTrue(app(Domains::class)->isServedHost('i.example.com'));
        $this->assertFalse(app(Domains::class)->isServedHost('example.com'));
        $verifiedAt = Domain::findOrFail($id)->verified_at;

        // A failing recheck shows the problem but does not withdraw the verification: the URLs built from the domain must not flip
        $this->fakeAnswers([]);
        $result = $this->postJson("/domains/$id/verify")->assertJsonPath('verified', true)->json();
        $this->assertFalse($result['checks'][0]['ok']);
        $this->assertTrue(app(Domains::class)->isServedHost('i.example.com'));
        $this->assertEquals($verifiedAt, Domain::findOrFail($id)->verified_at);
    }

    public function test_a_redirect_to_https_on_the_same_host_is_followed_but_not_to_another_host(): void
    {
        $this->actingAs($this->user(true));
        $same = $this->postJson('/domains', ['host' => 'files.example.com'])->json('id');
        $away = $this->postJson('/domains', ['host' => 'moved.example.com'])->json('id');
        $token = fn (string $id) => fn () => Http::response(Domain::findOrFail($id)->verification_token);
        $this->publicDns('files.example.com', 'moved.example.com');
        $path = '/.well-known/vulpload-verification.txt';

        $this->fakeAnswers([
            'http://files.example.com'.$path => Http::response('', 301, ['Location' => 'https://files.example.com'.$path]),
            'https://files.example.com'.$path => $token($same),
            'http://moved.example.com'.$path => Http::response('', 302, ['Location' => 'https://elsewhere.example.net'.$path]),
            'https://elsewhere.example.net'.$path => $token($away),
        ]);
        $this->postJson("/domains/$same/verify")->assertJsonPath('verified', true);
        $result = $this->postJson("/domains/$away/verify")->assertJsonPath('verified', false)->json();
        $this->assertStringContainsString('another host', $result['checks'][0]['detail']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'elsewhere.example.net'));
    }

    public function test_somebody_elses_answer_does_not_verify_a_domain(): void
    {
        $this->actingAs($this->user(true));
        $id = $this->postJson('/domains', ['host' => 'files.example.com'])->json('id');
        $this->publicDns('files.example.com');
        $path = '/.well-known/vulpload-verification.txt';

        $this->fakeAnswers(['http://files.example.com'.$path => Http::response('<html>parked domain</html>')]);
        $result = $this->postJson("/domains/$id/verify")->assertJsonPath('verified', false)->json();
        $this->assertStringContainsString('not with this domain', $result['checks'][0]['detail']);
        $this->assertFalse(Domain::findOrFail($id)->isVerified());
    }

    public function test_names_that_resolve_to_private_addresses_are_never_contacted(): void
    {
        $this->actingAs($this->user(true));
        $id = $this->postJson('/domains', ['host' => 'files.example.com'])->json('id');
        $this->dns(new FakeDns([], ['files.example.com' => ['93.184.216.34', '169.254.169.254']]));
        $this->fakeAnswers([]);

        $result = $this->postJson("/domains/$id/verify")->assertJsonPath('verified', false)->json();
        $this->assertStringContainsString('private or reserved', $result['checks'][0]['detail']);
        Http::assertNothingSent();

        $this->dns(new FakeDns(['files.example.com' => 'x'], ['files.example.com' => ['10.0.0.5']]));
        $this->assertStringContainsString('private or reserved', $this->postJson("/domains/$id/verify")->json('checks.0.detail'));

        // And a name without any address is reported as that
        $this->dns(new FakeDns);
        $this->assertStringContainsString('no address', $this->postJson("/domains/$id/verify")->json('checks.0.detail'));
    }

    public function test_the_verification_file_is_served_on_added_hostnames_only_even_before_they_are_verified(): void
    {
        $domain = $this->customDomain('i.pending.example', false);

        $this->call('GET', 'http://i.pending.example/.well-known/vulpload-verification.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSeeText($domain->verification_token);
        // Nothing is derived from the hostname: its parent, unknown names and the dashboard host get nothing
        foreach (['pending.example', 'stranger.example', 'example.test'] as $host) {
            $this->call('GET', "http://$host/.well-known/vulpload-verification.txt")->assertNotFound();
        }
    }

    public function test_every_domain_has_its_own_token(): void
    {
        $this->assertNotSame($this->customDomain('one.example')->verification_token, $this->customDomain('two.example')->verification_token);
    }

    public function test_a_domain_in_use_cannot_be_removed(): void
    {
        $admin = $this->user(true);
        $this->actingAs($admin);
        $used = $this->customDomain('used.example.com');
        $free = $this->customDomain('free.example.com');
        UploadFolder::create(['user_id' => $admin->id, 'name' => 'F', 'domain_id' => $used->id]);

        $this->deleteJson("/domains/{$used->id}")->assertStatus(422)->assertJsonPath('status', false);
        $this->assertNotNull(Domain::find($used->id));

        $this->deleteJson("/domains/{$free->id}")->assertOk();
        $this->assertNull(Domain::find($free->id));
    }
}

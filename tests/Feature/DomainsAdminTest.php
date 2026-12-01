<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\Dns\DnsResolver;
use App\Services\Domains;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        foreach (['files.example.com', 'example.test', 'i.files.example.net', 'https://files.example.net', 'files.example.net/path', 'files.example.net:8080', '*.example.net', 'localhost', 'under_score.example.net', ''] as $bad) {
            $this->postJson('/domains', ['host' => $bad])->assertStatus(422);
        }
        $this->assertSame(1, Domain::count());
    }

    public function test_a_domain_is_verified_when_both_names_point_at_the_instance(): void
    {
        $this->actingAs($this->user(true));
        $id = $this->postJson('/domains', ['host' => 'files.example.com'])->json('id');

        // Nothing set up yet
        $this->dns(new FakeDns);
        $result = $this->postJson("/domains/$id/verify")->assertOk()->assertJsonPath('verified', false)->json();
        $this->assertCount(2, $result['checks']);
        $this->assertStringContainsString('example.test', $result['checks'][0]['detail']);
        $this->assertFalse(Domain::findOrFail($id)->isVerified());

        // Only the page name is set up: still not verified, and the file host is what is reported missing
        $dns = $this->dns(new FakeDns(['files.example.com' => 'example.test']));
        $result = $this->postJson("/domains/$id/verify")->assertJsonPath('verified', false)->json();
        $this->assertTrue($result['checks'][0]['ok']);
        $this->assertFalse($result['checks'][1]['ok']);

        // Both, through a CNAME chain
        $dns->cnames['i.files.example.com'] = 'edge.example.net';
        $dns->cnames['edge.example.net'] = 'example.test';
        $this->postJson("/domains/$id/verify")->assertJsonPath('verified', true);
        $this->assertTrue(Domain::findOrFail($id)->isVerified());
        $this->assertTrue(app(Domains::class)->isServedHost('i.files.example.com'));

        // It stops counting as soon as a recheck fails
        unset($dns->cnames['i.files.example.com']);
        $this->postJson("/domains/$id/verify")->assertJsonPath('verified', false);
        $this->assertFalse(app(Domains::class)->isServedHost('files.example.com'));
    }

    public function test_an_apex_domain_can_use_the_instances_addresses_instead_of_a_cname(): void
    {
        $this->actingAs($this->user(true));
        $id = $this->postJson('/domains', ['host' => 'example.com'])->json('id');

        $this->dns(new FakeDns([], [
            'example.test' => ['203.0.113.10', '2001:db8::10'],
            'example.com' => ['203.0.113.10'],
            'i.example.com' => ['2001:db8::10'],
        ]));
        $this->postJson("/domains/$id/verify")->assertJsonPath('verified', true);

        // Somebody else's address is not enough
        $this->dns(new FakeDns([], ['example.test' => ['203.0.113.10'], 'example.com' => ['198.51.100.7'], 'i.example.com' => ['203.0.113.10']]));
        $this->postJson("/domains/$id/verify")->assertJsonPath('verified', false);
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

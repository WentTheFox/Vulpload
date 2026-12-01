<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Notifications\DomainStoppedWorking;
use App\Services\Dns\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeDns;
use Tests\TestCase;

class DomainProbesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret-password', 'is_admin' => true, 'lang' => 'hu']);
        // Public addresses, so the verifier is willing to contact the names
        $this->app->instance(DnsResolver::class, new FakeDns(addresses: ['shop.example.com' => ['203.0.113.7'], 'i.shop.example.com' => ['203.0.113.7']]));
    }

    private function domain(array $attributes = []): Domain
    {
        return Domain::create(['host' => 'shop.example.com', 'created_by' => $this->admin->id, 'verified_at' => now(), ...$attributes]);
    }

    private bool $up = true;

    /** Makes both names answer with the domain's token (up), or not at all (down); can be flipped between probes. */
    private function network(Domain $domain, bool $up): void
    {
        $this->up = $up;
        Http::fake(fn () => $this->up ? Http::response(Domain::find($domain->id)->verification_token) : throw new ConnectionException('Connection refused'));
    }

    private function probe(): void
    {
        $this->artisan('domains:reverify')->assertSuccessful();
    }

    public function test_it_takes_a_number_of_consecutive_failures_to_flag_a_domain_and_the_owner_is_told_once(): void
    {
        Notification::fake();
        $domain = $this->domain();
        $this->network($domain, false);

        $this->probe();
        $this->probe();
        $domain->refresh();
        $this->assertSame(2, $domain->failed_checks);
        $this->assertFalse($domain->isMisconfigured());
        Notification::assertNothingSent();

        $this->probe(); // the third in a row
        $domain->refresh();
        $this->assertTrue($domain->isMisconfigured());
        $this->assertNotNull($domain->notified_at);
        Notification::assertSentToTimes($this->admin, DomainStoppedWorking::class, 1);

        // Still down: no second mail for the same outage
        $this->probe();
        $this->probe();
        Notification::assertSentToTimes($this->admin, DomainStoppedWorking::class, 1);
        $this->assertSame(5, $domain->refresh()->failed_checks);
    }

    public function test_a_passing_probe_in_between_resets_the_count(): void
    {
        Notification::fake();
        $domain = $this->domain();

        $this->network($domain, false);
        $this->probe();
        $this->probe();
        $this->network($domain, true);
        $this->probe();
        $this->network($domain, false);
        $this->probe();
        $this->probe();

        $this->assertSame(2, $domain->refresh()->failed_checks);
        $this->assertFalse($domain->isMisconfigured());
        Notification::assertNothingSent();
    }

    public function test_recovery_clears_the_flag_and_a_new_outage_gets_its_own_mail(): void
    {
        Notification::fake();
        $domain = $this->domain();

        $this->network($domain, false);
        foreach (range(1, 3) as $_) {
            $this->probe();
        }
        $this->assertTrue($domain->refresh()->isMisconfigured());

        $this->network($domain, true);
        $this->probe();
        $domain->refresh();
        $this->assertFalse($domain->isMisconfigured());
        $this->assertSame(0, $domain->failed_checks);
        $this->assertNull($domain->notified_at);
        $this->assertTrue($domain->isVerified(), 'a verification is never withdrawn');

        $this->network($domain, false);
        foreach (range(1, 3) as $_) {
            $this->probe();
        }
        Notification::assertSentToTimes($this->admin, DomainStoppedWorking::class, 2);
    }

    public function test_every_admin_is_told_when_nobody_added_the_domain(): void
    {
        Notification::fake();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret-password', 'is_admin' => true]);
        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret-password']);
        $domain = $this->domain(['created_by' => null]);
        $this->network($domain, false);

        foreach (range(1, 3) as $_) {
            $this->probe();
        }

        Notification::assertSentTo([$this->admin, $other], DomainStoppedWorking::class);
        Notification::assertNotSentTo($member, DomainStoppedWorking::class);
    }

    public function test_only_the_creator_is_told_when_there_is_one(): void
    {
        Notification::fake();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret-password', 'is_admin' => true]);
        $domain = $this->domain(['created_by' => $other->id]);
        $this->network($domain, false);

        foreach (range(1, 3) as $_) {
            $this->probe();
        }

        Notification::assertSentTo($other, DomainStoppedWorking::class);
        Notification::assertNotSentTo($this->admin, DomainStoppedWorking::class);
    }

    public function test_unverified_domains_are_not_probed(): void
    {
        Notification::fake();
        $domain = $this->domain(['verified_at' => null]);
        $this->network($domain, false);

        foreach (range(1, 4) as $_) {
            $this->probe();
        }

        $this->assertSame(0, $domain->refresh()->failed_checks);
        $this->assertNull($domain->last_checked_at);
        Notification::assertNothingSent();
    }

    public function test_the_mail_names_the_domain_and_the_problem_in_the_owners_language(): void
    {
        $domain = $this->domain(['failed_checks' => 3, 'last_check' => [
            ['name' => 'shop.example.com', 'ok' => true, 'detail' => 'ok'],
            ['name' => 'i.shop.example.com', 'ok' => false, 'detail' => 'is not reachable'],
        ]]);

        $mail = (new DomainStoppedWorking($domain))->toMail($this->admin);
        $text = $mail->render()->toHtml();

        $this->assertStringContainsString('shop.example.com', $mail->subject);
        $this->assertStringContainsString('i.shop.example.com: is not reachable', $text);
        $this->assertStringNotContainsString('shop.example.com: ok', $text);
        $this->assertSame('hu', $this->admin->preferredLocale());
    }

    public function test_uploads_to_a_misconfigured_domain_are_refused_but_its_links_keep_working(): void
    {
        $domain = $this->domain();
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'secret-password']);
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Shop', 'domain_id' => $domain->id]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $file = fn () => UploadedFile::fake()->image('a.png', 10, 10);
        $this->postJson('http://shop.example.com/api/upload', ['upload_key' => $key, 'file' => $file()])->assertOk();

        $domain->update(['misconfigured_at' => now(), 'failed_checks' => 3]);

        // By the request's host, by the legacy parameter, through a folder key, and from the dashboard
        $this->postJson('http://shop.example.com/api/upload', ['upload_key' => $key, 'file' => $file()])
            ->assertStatus(422)->assertJsonPath('message', __('uploads.domain-misconfigured', ['host' => 'shop.example.com']));
        $this->postJson('http://example.test/api/upload', ['upload_key' => $key, 'domain' => 'shop.example.com', 'file' => $file()])->assertStatus(422);
        $folderKey = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $folderKey->generateUploadKey();
        $folderKey->save();
        $this->postJson("/api/upload/{$folderKey->upload_key}", ['file' => $file()])->assertStatus(422);
        $this->actingAs($user)->postJson('/uploads/upload', ['file' => $file(), 'folder' => $folder->id])->assertJson(['status' => false]);
        $this->assertSame(1, Upload::count());

        // Reading is not affected
        $this->get("http://shop.example.com/s/{$folder->share_token}")->assertOk();

        // Fixed: uploads resume
        $domain->update(['misconfigured_at' => null, 'failed_checks' => 0]);
        $this->postJson('http://shop.example.com/api/upload', ['upload_key' => $key, 'file' => $file()])->assertOk();
    }

    public function test_a_manual_check_neither_counts_nor_withdraws_but_a_pass_clears_the_flag(): void
    {
        $domain = $this->domain(['misconfigured_at' => now(), 'failed_checks' => 3, 'notified_at' => now()]);
        $this->actingAs($this->admin);

        $this->network($domain, false);
        $this->postJson("/domains/{$domain->id}/verify")->assertOk()->assertJsonPath('verified', true)->assertJsonPath('misconfigured', true);
        $this->assertSame(3, $domain->refresh()->failed_checks);

        $this->network($domain, true);
        $this->postJson("/domains/{$domain->id}/verify")->assertOk()->assertJsonPath('misconfigured', false)->assertJsonPath('failed_checks', 0);
        $this->assertNull($domain->refresh()->notified_at);
    }

    public function test_the_domains_the_admin_adds_remember_who_added_them(): void
    {
        $this->actingAs($this->admin)->postJson('/domains', ['host' => 'new.example.com'])->assertOk();

        $this->assertSame($this->admin->id, Domain::where('host', 'new.example.com')->firstOrFail()->created_by);
    }

    public function test_the_probe_runs_hourly(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('domains:reverify')->assertSuccessful();
    }
}

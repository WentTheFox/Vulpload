<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CloudflareSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ZONE = '0123456789abcdef0123456789abcdef';

    private const TOKEN = 'cf-token-that-must-stay-secret';

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->domain = $this->customDomain('shop.example.com');
    }

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-password', 'is_admin' => true]);
    }

    private function save(array $data = []): TestResponse
    {
        return $this->putJson("/domains/{$this->domain->id}/cloudflare", $data + ['zone_id' => self::ZONE, 'api_token' => self::TOKEN]);
    }

    public function test_only_admins_touch_the_credentials(): void
    {
        $this->save()->assertUnauthorized();

        $this->actingAs(User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'secret-password']));
        $this->save()->assertForbidden();
        $this->deleteJson("/domains/{$this->domain->id}/cloudflare")->assertForbidden();
        $this->postJson("/domains/{$this->domain->id}/cloudflare/test")->assertForbidden();
        $this->assertFalse($this->domain->refresh()->hasCloudflare());
    }

    public function test_saving_stores_them_but_the_token_is_never_sent_back(): void
    {
        $this->actingAs($this->admin());

        $response = $this->save(['zone_id' => strtoupper(self::ZONE)])->assertOk()
            ->assertJsonPath('cloudflare_configured', true)->assertJsonPath('cloudflare_zone_id', self::ZONE);

        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $this->getJson('/domains/data')->getContent());
        $this->assertSame(self::TOKEN, $this->domain->refresh()->cloudflare_api_token);
        $this->assertStringNotContainsString(self::TOKEN, DB::table('domains')->where('id', $this->domain->id)->value('cloudflare_api_token'));
    }

    public function test_the_input_is_validated(): void
    {
        $this->actingAs($this->admin());

        foreach (['', 'not-a-zone', str_repeat('g', 32), substr(self::ZONE, 1)] as $zone) {
            $this->save(['zone_id' => $zone])->assertStatus(422);
        }
        $this->save(['api_token' => null])->assertStatus(422); // no token yet: required
        $this->save(['api_token' => 'short'])->assertStatus(422);
        $this->assertFalse($this->domain->refresh()->hasCloudflare());
    }

    public function test_a_blank_token_keeps_the_saved_one_and_a_new_one_replaces_it(): void
    {
        $this->actingAs($this->admin());
        $this->save()->assertOk();

        $other = 'ffffffffffffffffffffffffffffffff';
        $this->save(['zone_id' => $other, 'api_token' => null])->assertOk()->assertJsonPath('cloudflare_zone_id', $other);
        $this->assertSame(self::TOKEN, $this->domain->refresh()->cloudflare_api_token);

        $this->save(['api_token' => 'a-brand-new-token-1234567890'])->assertOk();
        $this->assertSame('a-brand-new-token-1234567890', $this->domain->refresh()->cloudflare_api_token);
    }

    public function test_the_test_button_purges_a_harmless_url_and_records_the_outcome(): void
    {
        $this->actingAs($this->admin());
        $this->save()->assertOk();

        // One fake whose answer is swapped: a second Http::fake would not replace the first
        $answer = Http::response(['success' => true]);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $this->postJson("/domains/{$this->domain->id}/cloudflare/test")->assertOk()
            ->assertJsonPath('cloudflare_last_error', null)->assertJson(fn ($json) => $json->whereNot('cloudflare_last_purged_at', null)->etc());
        Http::assertSent(fn ($request) => $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.self::ZONE.'/purge_cache'
            && $request->data() === ['files' => ['https://i.shop.example.com/.vulpload-purge-test']]
            && $request->header('Authorization') === ['Bearer '.self::TOKEN]);

        $answer = Http::response(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Invalid access token']]], 403);
        $this->postJson("/domains/{$this->domain->id}/cloudflare/test")->assertOk()
            ->assertJsonPath('cloudflare_last_error', 'Cloudflare answered HTTP 403: 9109 Invalid access token');
    }

    public function test_the_test_needs_credentials_and_changing_them_forgets_the_old_result(): void
    {
        $this->actingAs($this->admin());
        $this->postJson("/domains/{$this->domain->id}/cloudflare/test")->assertStatus(422)->assertJsonPath('message', __('domains.cloudflare-not-configured'));

        $this->save()->assertOk();
        $this->domain->forceFill(['cloudflare_last_error' => 'old', 'cloudflare_last_purged_at' => now()])->save();
        $this->save(['api_token' => null])->assertOk()->assertJsonPath('cloudflare_last_error', null)->assertJsonPath('cloudflare_last_purged_at', null);
    }

    public function test_removing_clears_everything(): void
    {
        $this->actingAs($this->admin());
        $this->save()->assertOk();

        $this->deleteJson("/domains/{$this->domain->id}/cloudflare")->assertOk()->assertJsonPath('cloudflare_configured', false);

        $domain = $this->domain->refresh();
        $this->assertNull($domain->cloudflare_zone_id);
        $this->assertNull($domain->cloudflare_api_token);
        $this->assertFalse($domain->hasCloudflare());
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function register(string $email = 'first@example.com')
    {
        return $this->post('/register', [
            'name' => 'First', 'email' => $email, 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password',
        ]);
    }

    public function test_the_first_account_can_register_and_becomes_admin_with_an_upload_key(): void
    {
        $this->register()->assertRedirect('/uploads');

        $user = User::firstOrFail();
        $this->assertTrue($user->is_admin);
        $this->assertNotNull($user->rootImageUploadKey()->first());
        $this->assertAuthenticatedAs($user);
    }

    public function test_registration_is_closed_after_the_first_account_unless_enabled(): void
    {
        $this->register();
        auth()->logout();

        $this->get('/register')->assertNotFound();
        $this->register('second@example.com')->assertNotFound();
        $this->assertSame(1, User::count());

        config(['vulpload.registration_enabled' => true]);
        $this->register('second@example.com')->assertRedirect('/uploads');
        $this->assertFalse(User::where('email', 'second@example.com')->firstOrFail()->is_admin);
    }

    public function test_login_and_logout(): void
    {
        User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'a-long-password']);

        $this->post('/login', ['email' => 'u@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => 'u@example.com', 'password' => 'a-long-password'])->assertRedirect('/uploads');
        $this->assertAuthenticated();
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_the_app_requires_login(): void
    {
        $this->get('/uploads')->assertRedirect('/login');
        $this->getJson('/uploads/list')->assertUnauthorized();
        $this->getJson('/uploads/folders')->assertUnauthorized();
    }

    public function test_dashboard_tab_title_matches_the_active_navigation_item(): void
    {
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'a-long-password', 'is_admin' => true]);
        $this->actingAs($user);

        foreach (['/uploads' => 'ui.nav-uploads', '/account' => 'ui.nav-account', '/domains' => 'ui.nav-domains'] as $path => $key) {
            $this->get($path)->assertOk()->assertSee('<title>'.e(__($key)).' · '.e(config('app.name')).'</title>', false);
        }
    }

    public function test_login_is_throttled(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->post('/login', ['email' => 'x@example.com', 'password' => 'nope'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'x@example.com', 'password' => 'nope'])->assertStatus(429);
    }

    public function test_two_factor_login_needs_a_valid_code(): void
    {
        $google = new Google2FA;
        $secret = $google->generateSecretKey();
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'a-long-password']);
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'u@example.com', 'password' => 'a-long-password'])->assertRedirect('/login/2fa');
        $this->assertGuest();
        $this->post('/login/2fa', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/2fa', ['code' => $google->getCurrentOtp($secret)])->assertRedirect('/uploads');
        $this->assertAuthenticatedAs($user);
    }

    public function test_two_factor_setup_from_the_account_page(): void
    {
        $google = new Google2FA;
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'a-long-password']);
        $this->actingAs($user);

        $setup = $this->postJson('/account/2fa/setup')->assertOk()->json('two_factor_pending');
        $this->assertNotEmpty($setup['qr_code_svg']);
        $this->postJson('/account/2fa/confirm', ['code' => '000000'])->assertJson(['status' => false]);
        $this->postJson('/account/2fa/confirm', ['code' => $google->getCurrentOtp($setup['secret'])])->assertJson(['two_factor_enabled' => true]);

        $this->postJson('/account/2fa/disable', ['current_password' => 'wrong'])->assertStatus(422);
        $this->postJson('/account/2fa/disable', ['current_password' => 'a-long-password'])->assertJson(['two_factor_enabled' => false]);
    }

    public function test_password_reset_does_not_reveal_whether_an_account_exists(): void
    {
        User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'a-long-password']);
        $known = $this->post('/forgot-password', ['email' => 'u@example.com']);
        $unknown = $this->post('/forgot-password', ['email' => 'nobody@example.com']);

        $this->assertSame($known->getSession()->get('status'), $unknown->getSession()->get('status'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passkeys\Passkey;
use Tests\TestCase;

class PasskeysTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'u@example.com'): User
    {
        return User::create(['name' => 'U', 'email' => $email, 'password' => 'a-long-password']);
    }

    private function passkey(User $user, string $name = 'Laptop'): Passkey
    {
        return $user->passkeys()->create(['name' => $name, 'credential_id' => bin2hex(random_bytes(16)), 'credential' => ['id' => 'x']]);
    }

    public function test_the_account_lists_the_passkeys(): void
    {
        $user = $this->user();
        $this->passkey($user, 'Laptop');
        $this->passkey($this->user('other@example.com'), 'Not mine');

        $this->actingAs($user)->getJson('/account/data')
            ->assertOk()
            ->assertJsonCount(1, 'passkeys')
            ->assertJsonPath('passkeys.0.name', 'Laptop');
    }

    public function test_adding_a_passkey_needs_a_signed_in_user_and_a_recent_password_confirmation(): void
    {
        $this->getJson('/user/passkeys/options')->assertUnauthorized();

        $this->actingAs($this->user());
        $this->getJson('/user/passkeys/options')->assertStatus(423);

        $this->postJson('/confirm-password', ['password' => 'wrong'])->assertStatus(422);
        $this->getJson('/user/passkeys/options')->assertStatus(423);

        $this->postJson('/confirm-password', ['password' => 'a-long-password'])->assertOk();
        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');
        $this->assertSame('example.test', $options['rp']['id']);
        $this->assertSame('u@example.com', $options['user']['name']);
    }

    public function test_a_passkey_is_only_removable_by_its_owner_after_confirming_the_password(): void
    {
        $owner = $this->user();
        $mine = $this->passkey($owner);
        $theirs = $this->passkey($this->user('other@example.com'));

        $this->actingAs($owner)->deleteJson("/user/passkeys/{$mine->id}")->assertStatus(423);
        $this->postJson('/confirm-password', ['password' => 'a-long-password'])->assertOk();

        $this->deleteJson("/user/passkeys/{$theirs->id}")->assertForbidden();
        $this->assertNotNull(Passkey::find($theirs->id));

        $this->deleteJson("/user/passkeys/{$mine->id}")->assertSuccessful();
        $this->assertNull(Passkey::find($mine->id));
    }

    public function test_login_options_are_public_but_a_forged_credential_does_not_sign_in(): void
    {
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->assertSame('example.test', $options['rpId']);
        $this->assertNotEmpty($options['challenge']);

        $this->postJson('/passkeys/login', ['credential' => [
            'id' => 'AAAA', 'rawId' => 'AAAA', 'type' => 'public-key',
            'response' => ['clientDataJSON' => 'AAAA', 'authenticatorData' => 'AAAA', 'signature' => 'AAAA'],
        ]])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_the_login_page_offers_passkeys(): void
    {
        $this->get('/login')->assertOk()->assertSee('passkey-login', false)->assertSee(__('auth.sign-in-passkey'));
    }

    public function test_passkeys_go_with_the_account(): void
    {
        $user = $this->user();
        $this->passkey($user);

        $user->delete();

        $this->assertSame(0, Passkey::count());
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Domains;
use App\Support\Response;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use PragmaRX\Google2FA\Google2FA;

/** Profile, password and two-factor settings of the signed-in user (JSON for the Vue app). */
class AccountController extends Controller
{
    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function accountJson(Request $request): array
    {
        $user = $this->user();
        $pending = null;
        if ($secret = $request->session()->get('2fa_pending_secret')) {
            $url = (new Google2FA)->getQRCodeUrl(config('app.name'), $user->email, $secret);
            $svg = (new Writer(new ImageRenderer(new RendererStyle(192), new SvgImageBackEnd)))->writeString($url);
            $pending = ['secret' => $secret, 'qr_code_svg' => preg_replace('/^<\?xml.*\?>\s*/', '', $svg)];
        }

        return [
            'name' => $user->name,
            'email' => $user->email,
            'lang' => $user->lang,
            'is_admin' => $user->is_admin,
            'default_domain_id' => app(Domains::class)->usableId($user->default_domain_id),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'two_factor_pending' => $pending,
            'passkeys' => $user->passkeys()->orderBy('created_at')->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'authenticator' => $p->authenticator,
                'created_at' => $p->created_at?->toIso8601String(),
                'last_used_at' => $p->last_used_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /** Marks the session as recently re-authenticated, for the actions behind the password.confirm middleware. */
    public function confirmPassword(Request $request)
    {
        $request->validate(['password' => 'required|string']);
        if (! Hash::check($request->input('password'), $this->user()->password)) {
            return Response::fail(__('auth.failed'));
        }
        $request->session()->put('auth.password_confirmed_at', time());

        return Response::done();
    }

    public function show(Request $request)
    {
        return Response::done($this->accountJson($request));
    }

    public function profile(Request $request)
    {
        $user = $this->user();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,'.$user->id.',id',
            'lang' => 'required|in:'.implode(',', array_keys(config('vulpload.languages'))),
        ]);
        $user->update($data);

        return Response::done($this->accountJson($request));
    }

    /** The domain this account's uploads use when a request names none (null clears it). */
    public function defaultDomain(Request $request, Domains $domains)
    {
        $data = $request->validate(['domain_id' => 'nullable|string']);
        $domainId = $data['domain_id'] ?? null;
        if ($domainId !== null && $domains->usableId($domainId) === null) {
            return Response::fail(__('uploads.domain-not-found'));
        }
        $this->user()->update(['default_domain_id' => $domainId]);

        return Response::done($this->accountJson($request));
    }

    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|current_password',
            'password' => ['required', 'confirmed', Password::min(10)],
        ]);
        $this->user()->update(['password' => $data['password']]);

        return Response::success(__('account.password-changed'));
    }

    public function twoFactorSetup(Request $request)
    {
        if (! $request->session()->has('2fa_pending_secret')) {
            $request->session()->put('2fa_pending_secret', (new Google2FA)->generateSecretKey());
        }

        return Response::done($this->accountJson($request));
    }

    public function twoFactorConfirm(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $secret = $request->session()->get('2fa_pending_secret');
        if (! $secret) {
            return Response::fail(__('account.2fa-no-pending-setup'));
        }
        if (! (new Google2FA)->verifyKey($secret, preg_replace('/\s+/', '', $request->input('code')))) {
            return Response::fail(__('auth.2fa-invalid-code'));
        }

        $user = $this->user();
        $user->two_factor_secret = $secret;
        $user->two_factor_confirmed_at = now();
        $user->save();
        $request->session()->forget('2fa_pending_secret');

        return Response::done($this->accountJson($request));
    }

    public function twoFactorDisable(Request $request)
    {
        $request->validate(['current_password' => 'required|current_password']);
        $user = $this->user();
        $user->two_factor_secret = null;
        $user->two_factor_confirmed_at = null;
        $user->save();

        return Response::done($this->accountJson($request));
    }
}

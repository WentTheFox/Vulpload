<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

class LoginController extends Controller
{
    public function show()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $remember = $request->boolean('remember');

        $user = User::where('email', $credentials['email'])->first();
        if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
            return back()->withInput($request->only('email'))->withErrors(['email' => __('auth.failed')]);
        }

        if ($user->hasTwoFactorEnabled()) {
            // Not signed in yet: only the second step can finish this
            $request->session()->regenerate();
            $request->session()->put('2fa_challenge', ['id' => $user->id, 'remember' => $remember]);

            return redirect()->route('2fa.challenge');
        }

        Auth::login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended('/uploads');
    }

    public function showChallenge(Request $request)
    {
        if (! $request->session()->has('2fa_challenge')) {
            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge');
    }

    public function verifyChallenge(Request $request)
    {
        $challenge = $request->session()->get('2fa_challenge');
        if (! $challenge) {
            return redirect()->route('login');
        }
        $request->validate(['code' => 'required|string']);

        $user = User::find($challenge['id']);
        if (! $user || ! $user->hasTwoFactorEnabled() || ! (new Google2FA)->verifyKey($user->two_factor_secret, preg_replace('/\s+/', '', $request->input('code')))) {
            return back()->withErrors(['code' => __('auth.2fa-invalid-code')]);
        }

        $request->session()->forget('2fa_challenge');
        $request->session()->regenerate();
        Auth::login($user, $challenge['remember']);

        return redirect()->intended('/uploads');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}

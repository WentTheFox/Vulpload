<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class RegisterController extends Controller
{
    /** Open to anyone only while REGISTRATION_ENABLED is on; the very first account can always be created. */
    private function open(): bool
    {
        return config('vulpload.registration_enabled') || ! User::query()->exists();
    }

    public function show()
    {
        abort_unless($this->open(), 404);

        return view('auth.register');
    }

    public function register(Request $request)
    {
        abort_unless($this->open(), 404);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(10)],
        ]);

        $user = new User($data);
        $user->is_admin = ! User::query()->exists(); // the first account administers the instance
        $user->lang = array_key_exists($request->getPreferredLanguage(array_keys(config('vulpload.languages'))) ?? '', config('vulpload.languages')) ? $request->getPreferredLanguage(array_keys(config('vulpload.languages'))) : 'en';
        $user->save();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/uploads');
    }
}

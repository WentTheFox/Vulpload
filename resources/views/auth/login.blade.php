@extends('layouts.guest')
@section('title', __('auth.sign-in'))
@section('content')
    <form method="post" action="/login">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="email">{{ __('auth.email') }}</label>
            <input class="form-control @error('email') is-invalid @enderror" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username webauthn">
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-3">
            <label class="form-label" for="password">{{ __('auth.password') }}</label>
            <input class="form-control" id="password" name="password" type="password" required autocomplete="current-password">
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="remember" id="remember" value="1">
            <label class="form-check-label" for="remember">{{ __('auth.remember') }}</label>
        </div>
        <button class="btn btn-primary" type="submit">{{ __('auth.sign-in') }}</button>
        <a class="ms-3" href="{{ route('password.request') }}">{{ __('auth.forgot') }}</a>
    </form>
    <div id="passkey-login" class="mt-4 d-none" data-redirect="/uploads"
         data-label-failed="{{ __('auth.passkey-failed') }}" data-label-cancelled="{{ __('auth.passkey-cancelled') }}">
        <hr>
        <button type="button" class="btn btn-outline-primary" id="passkey-login-button">{{ __('auth.sign-in-passkey') }}</button>
        <div class="text-danger small mt-2" id="passkey-login-error" role="alert"></div>
    </div>
    @if(config('vulpload.registration_enabled') || ! \App\Models\User::query()->exists())
        <p class="mt-4"><a href="{{ route('register') }}">{{ __('auth.register') }}</a></p>
    @endif
@endsection

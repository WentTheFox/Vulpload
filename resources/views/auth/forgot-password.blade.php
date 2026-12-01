@extends('layouts.guest')
@section('title', __('auth.reset-password'))
@section('content')
    <form method="post" action="{{ route('password.email') }}">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="email">{{ __('auth.email') }}</label>
            <input class="form-control @error('email') is-invalid @enderror" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus>
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <button class="btn btn-primary" type="submit">{{ __('auth.send-reset-link') }}</button>
        <a class="ms-3" href="{{ route('login') }}">{{ __('auth.sign-in') }}</a>
    </form>
@endsection

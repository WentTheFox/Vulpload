@extends('layouts.guest')
@section('title', __('auth.reset-password'))
@section('content')
    <form method="post" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div class="mb-3">
            <label class="form-label" for="email">{{ __('auth.email') }}</label>
            <input class="form-control @error('email') is-invalid @enderror" id="email" name="email" type="email" value="{{ old('email', $email) }}" required>
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        @foreach([['password', 'auth.password'], ['password_confirmation', 'auth.password-confirm']] as [$field, $label])
            <div class="mb-3">
                <label class="form-label" for="{{ $field }}">{{ __($label) }}</label>
                <input class="form-control @error($field) is-invalid @enderror" id="{{ $field }}" name="{{ $field }}" type="password" autocomplete="new-password" required>
                @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endforeach
        <button class="btn btn-primary" type="submit">{{ __('auth.reset-password') }}</button>
    </form>
@endsection

@extends('layouts.guest')
@section('title', __('auth.2fa-title'))
@section('content')
    <h2 class="h5">{{ __('auth.2fa-title') }}</h2>
    <p>{{ __('auth.2fa-description') }}</p>
    <form method="post" action="{{ route('2fa.verify') }}">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="code">{{ __('auth.2fa-field-code') }}</label>
            <input class="form-control @error('code') is-invalid @enderror" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus>
            @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <button class="btn btn-primary" type="submit">{{ __('auth.2fa-btn-verify') }}</button>
    </form>
@endsection

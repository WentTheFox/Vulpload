@extends('layouts.guest')
@section('title', __('auth.register'))
@section('content')
    @if(! \App\Models\User::query()->exists())<p class="text-body-secondary">{{ __('auth.first-account') }}</p>@endif
    <form method="post" action="/register">
        @csrf
        @foreach([['name', 'text', 'name'], ['email', 'email', 'username'], ['password', 'password', 'new-password'], ['password_confirmation', 'password', 'new-password']] as [$field, $type, $auto])
            <div class="mb-3">
                <label class="form-label" for="{{ $field }}">{{ __($field === 'password_confirmation' ? 'auth.password-confirm' : 'auth.'.$field) }}</label>
                <input class="form-control @error($field) is-invalid @enderror" id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" autocomplete="{{ $auto }}" required value="{{ $type === 'password' ? '' : old($field) }}">
                @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        @endforeach
        <button class="btn btn-primary" type="submit">{{ __('auth.register') }}</button>
        <a class="ms-3" href="{{ route('login') }}">{{ __('auth.sign-in') }}</a>
    </form>
@endsection

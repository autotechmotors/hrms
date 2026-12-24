@extends('layouts.guest')
@section('title', 'Sign in')
@section('heading', 'Staff sign in')
@section('lead', 'Sign in with your Employee ID and password.')
@section('content')
    <form method="post" action="{{ route('login') }}">
        @csrf
        <x-text-field name="employee_id" label="Employee ID" type="text" required autofocus autocomplete="username" placeholder="e.g. AT00001" />
        <div class="mb-3">
            <label class="form-label" for="password">{{ __('Password') }} <span class="text-danger">*</span></label>
            <div class="password-wrap">
                <input
                    type="password"
                    name="password"
                    id="password"
                    class="form-control @error('password') is-invalid @enderror"
                    required
                    autocomplete="current-password"
                >
                <button type="button" class="toggle-password" data-toggle-password="#password">{{ __('Show') }}</button>
            </div>
            @error('password')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>
        <div class="guest-extra">
            <a class="guest-link" href="{{ route('password.request') }}">{{ __('Forgot password?') }}</a>
        </div>
        <button class="btn pr w-100" type="submit">{{ __('Sign in') }}</button>
    </form>
    <button class="btn pwa-guest" type="button" data-pwa-install hidden>
        <img src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="18" height="18">
        <span>{{ __('Install app') }}</span>
    </button>
@endsection

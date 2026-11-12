@extends('layouts.auth')

@section('title', 'Choose a new password')
@section('heading', 'Choose a new password')
@section('intro', 'Enter your email address and your new password.')

@section('form')
<form method="POST" action="{{ route('password.update.email') }}" class="space-y-5" data-auth-form>
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <x-input name="email" type="email" label="Email" :value="$email" required autocomplete="username" />
    <x-input name="password" type="password" label="New password" required autocomplete="new-password" hint="At least 8 characters, with letters and numbers." autofocus />
    <x-input name="password_confirmation" type="password" label="Confirm new password" required autocomplete="new-password" />
    <x-button full>Change password</x-button>
</form>
<p class="mt-4 text-center text-sm"><a href="{{ route('password.request') }}">Link expired? Request another</a></p>
@endsection

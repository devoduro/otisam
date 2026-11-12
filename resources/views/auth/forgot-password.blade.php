@extends('layouts.auth')

@section('title', 'Reset password')
@section('heading', 'Reset your password')
@section('intro', 'Enter your mobile number and we will text you a reset code, or your email address and we will email you a link.')

@section('form')
<form method="POST" action="{{ route('password.send') }}" class="space-y-5" data-auth-form>
    @csrf
    <x-input name="phone" label="Mobile number or email" required autocomplete="username" placeholder="024 123 4567 or you@example.com" autofocus />
    <x-button full>Send reset code or link</x-button>
</form>
@endsection

@section('after')
<a href="{{ route('login') }}" class="font-semibold">Back to sign in</a>
@endsection

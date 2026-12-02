@extends('layouts.auth')

@section('title', 'Your phone number')
@section('heading', 'Welcome, '.strtok(auth()->user()->name, ' '))
@section('intro', 'Add your phone number so we can reach you about your classes. You can skip this and add it later in My profile.')

@section('form')
<form method="POST" action="{{ route('learn.phone.store') }}" class="space-y-5" data-auth-form>
    @csrf
    <x-input name="phone" type="tel" label="Phone number" required inputmode="tel" autocomplete="tel" placeholder="024 123 4567" />
    <x-button full>Save and continue</x-button>
</form>
<p class="mt-4 text-center text-sm"><a href="{{ route('learn.phone', ['skip' => 1]) }}" class="font-semibold">Skip for now</a></p>
@endsection

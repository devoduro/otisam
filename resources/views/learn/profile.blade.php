@extends('layouts.portal')

@section('title', 'My profile')
@section('subtitle', $user->isClassManaged() ? 'You sign in with your username '.$user->username.'. Ask your teacher if your name is wrong.' : 'Your details.')

@section('content')
<form method="POST" action="{{ route('learn.profile.update') }}" class="max-w-3xl space-y-6" data-auth-form>
    @csrf
    @method('PUT')

    <section class="panel space-y-5 p-6">
        <h2 class="font-bold text-gray-800">Your details</h2>
        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                <p class="mb-1.5 text-[13.5px] font-bold text-primary-800">Full name</p>
                <p class="rounded-xl bg-gray-50 px-3.5 py-3 text-[15px] text-gray-700">{{ $user->name }}</p>
            </div>
            @if ($user->isClassManaged())
                <x-input name="phone" type="tel" label="Phone number" inputmode="tel" autocomplete="tel" maxlength="20" :value="$user->phone" placeholder="024 123 4567" />
            @else
                <div>
                    <p class="mb-1.5 text-[13.5px] font-bold text-primary-800">Phone number</p>
                    <p class="rounded-xl bg-gray-50 px-3.5 py-3 text-[15px] text-gray-700">{{ $user->phone ?? '—' }}</p>
                </div>
            @endif
            <x-input name="email" type="email" label="Email" maxlength="150" autocomplete="email" :value="$user->email" />
            <x-input name="school_name" label="School" maxlength="150" :value="$profile->school_name" />
            <x-select name="region" label="Region" :options="config('platform.regions')" :value="$profile->region" />
        </div>
    </section>

    <section class="panel space-y-5 p-6">
        <h2 class="font-bold text-gray-800">Parent or guardian</h2>
        <div class="grid gap-5 sm:grid-cols-2">
            <x-input name="guardian_name" label="Name" maxlength="120" :value="$profile->guardian_name" />
            <x-input name="guardian_phone" type="tel" label="Phone number" inputmode="tel" maxlength="20" :value="$profile->guardian_phone" placeholder="024 123 4567" />
        </div>
    </section>

    <x-button icon="fa-floppy-disk">Save profile</x-button>
</form>
@endsection

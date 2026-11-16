@extends('layouts.portal')

@section('title', 'Live lessons')
@section('subtitle', 'Schedule an online lesson for a class. Students are told, and see the join button when it is time.')

@section('content')
@php
    $control = 'block w-full rounded-xl border-[1.5px] border-[#e2e0ea] bg-white px-3.5 py-3 text-[15px]';
    $label = 'mb-1.5 block text-[13.5px] font-bold text-primary-800';
    $first = old('provider', $available['zoom'] ? 'zoom' : ($available['meet'] ? 'meet' : 'link'));
@endphp
<x-flash />
<div class="grid gap-6 lg:grid-cols-3">
    <div class="space-y-6 lg:col-span-2">
        <section class="panel p-5" aria-labelledby="up-heading">
            <h2 id="up-heading" class="font-bold text-gray-800">Coming up</h2>
            @forelse ($upcoming as $s)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border-[1.5px] border-[#ece9f3] p-3">
                    <div class="min-w-0">
                        <p class="truncate font-semibold text-gray-800">{{ $s->title }}</p>
                        <p class="text-xs text-gray-500">{{ $s->classroom->name }} · {{ $s->starts_at->format('D j M, g:ia') }} · {{ $s->duration_minutes }} min · {{ $s->providerLabel() }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-button :href="$s->host_url ?: $s->join_url" target="_blank" rel="noopener" icon="fa-video" variant="accent">{{ $s->host_url ? 'Start' : 'Open' }}</x-button>
                        <form method="POST" action="{{ route('teach.lessons.cancel', $s) }}" onsubmit="return confirm('Cancel this lesson? The class will be told.')">
                            @csrf
                            <button type="submit" class="rounded-lg px-2 py-2 text-sm text-gray-500 hover:bg-red-50 hover:text-red-600"><i class="fas fa-ban mr-1" aria-hidden="true"></i>Cancel</button>
                        </form>
                    </div>
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-500">No lessons scheduled. Use the form to plan one.</p>
            @endforelse
        </section>

        @if ($past->isNotEmpty())
            <section class="panel p-5" aria-labelledby="past-heading">
                <h2 id="past-heading" class="font-bold text-gray-800">Earlier</h2>
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    @foreach ($past as $s)
                        <li class="flex items-center justify-between gap-3 py-2">
                            <span class="min-w-0 truncate {{ $s->isCancelled() ? 'text-gray-400 line-through' : 'text-gray-700' }}">{{ $s->title }} <span class="text-xs text-gray-400">· {{ $s->classroom->name }}</span></span>
                            <span class="shrink-0 text-xs text-gray-400">{{ $s->isCancelled() ? 'Cancelled · ' : '' }}{{ $s->starts_at->format('j M, g:ia') }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

    <form method="POST" action="{{ route('teach.lessons.store') }}" class="panel space-y-4 p-5" x-data="{ provider: '{{ $first }}' }">
        @csrf
        <h2 class="font-bold text-gray-800">Schedule a lesson</h2>
        @if ($classes->isEmpty())
            <p class="text-sm text-gray-500">Create a class first: <a href="{{ route('teach.classes.create') }}">New class</a>.</p>
        @else
            <div>
                <label for="class" class="{{ $label }}">Class</label>
                <select id="class" name="class" required class="{{ $control }}">
                    @foreach ($classes as $c)<option value="{{ $c->ulid }}" @selected(old('class', $preselected) === $c->ulid)>{{ $c->name }}</option>@endforeach
                </select>
                @error('class')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <x-input name="title" label="Topic" required maxlength="150" :value="old('title')" placeholder="e.g. Binary numbers: revision" />
            <div class="grid grid-cols-2 gap-3">
                <x-input name="date" type="date" label="Date" required :value="old('date', now()->format('Y-m-d'))" />
                <x-input name="time" type="time" label="Starts" required :value="old('time', '08:00')" />
            </div>
            <x-input name="duration_minutes" type="number" label="Length (minutes)" required min="10" max="240" :value="old('duration_minutes', 40)" />

            <fieldset>
                <legend class="{{ $label }}">Hold it on</legend>
                @foreach ($providers as $key => $name)
                    <label class="mb-1 flex items-center gap-2 text-sm {{ $available[$key] ? '' : 'text-gray-400' }}">
                        <input type="radio" name="provider" value="{{ $key }}" x-model="provider" @disabled(! $available[$key])> {{ $name }}@unless ($available[$key]) <span class="text-xs">(not set up on this site)</span>@endunless
                    </label>
                @endforeach
            </fieldset>
            <div x-show="provider === 'link'" x-cloak>
                <x-input name="join_url" type="url" label="Meeting link" :value="old('join_url')" placeholder="https://meet.google.com/abc-defg-hij" hint="Any https link: Meet, Zoom, Teams." />
                @error('join_url')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="description" class="{{ $label }}">Note for students <span class="font-normal text-gray-500">(optional)</span></label>
                <textarea id="description" name="description" rows="2" maxlength="1000" class="{{ $control }}">{{ old('description') }}</textarea>
            </div>
            <label class="flex items-center gap-2 text-sm font-semibold text-gray-700"><input type="hidden" name="notify" value="0"><input type="checkbox" name="notify" value="1" checked class="h-4 w-4 accent-[#28409e]"> Tell the class by SMS or email</label>
            @error('date')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            <x-button full icon="fa-calendar-plus">Schedule lesson</x-button>
        @endif
    </form>
</div>
@endsection

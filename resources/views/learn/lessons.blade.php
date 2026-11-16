@extends('layouts.portal')

@section('title', 'Live lessons')
@section('subtitle', 'Online lessons your teachers have planned. The join button appears '.\App\Models\Classroom\LessonSession::EARLY_MINUTES.' minutes before the start.')

@section('content')
<div class="max-w-3xl space-y-3">
    @forelse ($lessons as $s)
        <section class="panel flex flex-wrap items-center justify-between gap-4 p-5 {{ $s->isJoinable() ? 'ring-2 ring-green-400' : '' }}">
            <div class="min-w-0">
                <p class="font-bold text-gray-800">{{ $s->title }}</p>
                <p class="text-sm text-gray-500">{{ $s->classroom->name }} · {{ $s->teacher?->name }}</p>
                <p class="mt-1 text-sm text-gray-700"><i class="far fa-clock mr-1" aria-hidden="true"></i>{{ $s->starts_at->format('l j F, g:ia') }} · {{ $s->duration_minutes }} min · {{ $s->providerLabel() }}</p>
                @if ($s->description)<p class="mt-1 whitespace-pre-line text-sm text-gray-600">{{ $s->description }}</p>@endif
            </div>
            @if ($s->isJoinable())
                <div class="text-right">
                    <x-button variant="accent" :href="$s->join_url" target="_blank" rel="noopener" icon="fa-video">Join lesson</x-button>
                    @if ($s->passcode)<p class="mt-1 text-xs text-gray-500">Passcode: <span class="font-mono">{{ $s->passcode }}</span></p>@endif
                </div>
            @else
                <p class="text-sm text-gray-500">Starts {{ $s->starts_at->diffForHumans() }}</p>
            @endif
        </section>
    @empty
        <p class="panel p-6 text-center text-gray-500">No live lessons are planned. Your teacher will tell you when one is.</p>
    @endforelse
</div>
@endsection

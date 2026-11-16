@extends('layouts.portal')

@section('title', 'Student activity')
@section('subtitle', 'When your students signed in, what they started and handed in, and the practice they did. Only your own classes.')

@section('actions')
    <x-button variant="outline" :href="route('teach.activity.download', $filters + ['type' => 'summary'])" icon="fa-file-csv">Summary (CSV)</x-button>
    <x-button variant="outline" :href="route('teach.activity.download', $filters + ['type' => 'log'])" icon="fa-file-csv">Full log (CSV)</x-button>
@endsection

@section('content')
@php
    $control = 'block w-full rounded-xl border-[1.5px] border-[#e2e0ea] bg-white px-3 py-2.5 text-sm text-[#241038]';
    $ago = fn ($when) => $when ? $when->diffForHumans() : 'Never';
@endphp
<form method="GET" action="{{ route('teach.activity.index') }}" class="grid items-end gap-3 rounded-2xl bg-white p-4 shadow-card ring-1 ring-[#ece9f3] sm:grid-cols-4">
    <div>
        <label for="f-class" class="mb-1 block text-[13px] font-bold text-primary-800">Class</label>
        <select id="f-class" name="class" class="{{ $control }}">
            <option value="">All my classes</option>
            @foreach ($myClasses as $c)<option value="{{ $c->ulid }}" @selected($filters['class'] === $c->ulid)>{{ $c->name }}{{ $c->archived_at ? ' (archived)' : '' }}</option>@endforeach
        </select>
    </div>
    <div>
        <label for="f-period" class="mb-1 block text-[13px] font-bold text-primary-800">Period</label>
        <select id="f-period" name="period" class="{{ $control }}">
            @foreach ($periods as $key => $label)<option value="{{ $key }}" @selected((string) $filters['period'] === (string) $key)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="flex gap-2 sm:col-span-2">
        <x-button icon="fa-filter">Show</x-button>
        @if ($student)<x-button :href="route('teach.activity.index', ['class' => $filters['class'], 'period' => $filters['period']])" variant="ghost">All students</x-button>@endif
    </div>
</form>

@forelse ($classes as $c)
    <section class="panel mt-6 overflow-x-auto p-0" aria-labelledby="class-{{ $c['classroom']->id }}">
        <div class="flex items-center justify-between gap-3 px-5 pt-5">
            <h2 id="class-{{ $c['classroom']->id }}" class="font-bold text-gray-800">{{ $c['classroom']->name }} <span class="text-sm font-normal text-gray-500">({{ count($c['rows']) }} {{ \Illuminate\Support\Str::plural('student', count($c['rows'])) }})</span></h2>
            <a href="{{ route('teach.classes.show', $c['classroom']) }}" class="text-sm font-semibold">Open class</a>
        </div>
        <table class="mt-3 w-full min-w-[56rem] text-left text-sm">
            <thead class="border-b border-gray-100 text-xs uppercase tracking-wide text-gray-500">
                <tr><th class="px-5 py-2">Student</th><th class="px-3 py-2">Last sign-in</th><th class="px-3 py-2">Last active</th><th class="px-3 py-2 text-right">Sign-ins</th><th class="px-3 py-2 text-right">Work done</th><th class="px-3 py-2 text-right">Avg quiz</th><th class="px-3 py-2 text-right">Left page</th><th class="px-3 py-2 text-right">Practice</th></tr>
            </thead>
            <tbody>
                @foreach ($c['rows'] as $r)
                    <tr class="border-b border-gray-50 last:border-0 {{ $student === $r['id'] ? 'bg-gold-50' : '' }}">
                        <td class="px-5 py-2.5"><a href="{{ route('teach.activity.index', ['class' => $c['classroom']->ulid, 'period' => $filters['period'], 'student' => $r['id']]) }}" class="font-medium no-underline">{{ $r['name'] }}</a>@if ($r['username'])<span class="block font-mono text-xs text-gray-400">{{ $r['username'] }}</span>@endif</td>
                        <td class="px-3 py-2.5 {{ $r['last_login'] ? 'text-gray-700' : 'text-red-600' }}">{{ $ago($r['last_login']) }}</td>
                        <td class="px-3 py-2.5 text-gray-700">{{ $ago($r['last_active']) }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums">{{ $r['signins'] }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums">{{ $r['submitted'] }}/{{ $r['published'] }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums">{{ $r['average'] !== null ? $r['average'].'%' : '–' }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums {{ $r['left_page'] > 3 ? 'font-semibold text-red-600' : '' }}">{{ $r['left_page'] }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums">{{ $r['practice'] }}</td>
                    </tr>
                @endforeach
                @if (! count($c['rows']))<tr><td colspan="8" class="px-5 py-4 text-gray-500">No students in this class yet.</td></tr>@endif
            </tbody>
        </table>
    </section>
@empty
    <p class="panel mt-6 p-6 text-center text-gray-500">You have no classes yet. <a href="{{ route('teach.classes.create') }}">Create one</a> to see activity here.</p>
@endforelse

<section class="panel mt-6 p-5" aria-labelledby="log-heading">
    <h2 id="log-heading" class="font-bold text-gray-800">Activity log @if ($student)<span class="text-sm font-normal text-gray-500">for one student</span>@endif</h2>
    <p class="text-sm text-gray-500">Newest first. @if ($eventTotal > $events->count()) Showing {{ $events->count() }} of {{ $eventTotal }}; download the full log for the rest. @endif Sign-in addresses are not shown. Sign-ins are kept for 180 days.</p>
    <ul class="mt-3 divide-y divide-gray-100">
        @forelse ($events as $e)
            <li class="flex items-start gap-3 py-2 text-sm">
                <i class="fas {{ $e['icon'] }} mt-1 w-4 text-center text-gray-400" aria-hidden="true"></i>
                <div class="min-w-0 flex-1"><span class="font-medium text-gray-800">{{ $e['student'] }}</span> <span class="text-gray-600">{{ strtolower($e['type']) }}</span> <span class="text-gray-500">{{ $e['detail'] }}</span>@if (count($classes) > 1)<span class="text-xs text-gray-400"> · {{ $e['class'] }}</span>@endif</div>
                <time datetime="{{ $e['at']->toIso8601String() }}" title="{{ $e['at']->format('D j M Y, g:i a') }}" class="shrink-0 text-xs text-gray-400">{{ $e['at']->diffForHumans() }}</time>
            </li>
        @empty
            <li class="py-3 text-sm text-gray-500">No activity in this period.</li>
        @endforelse
    </ul>
</section>
@endsection

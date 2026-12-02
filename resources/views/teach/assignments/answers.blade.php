@extends('layouts.portal')

@php
    use App\Services\Classroom\QuizReport;
    $rows = collect($rows);
    $wrong = $rows->filter(fn ($r) => ! $r['right'] && ! $r['blank']);
    $blank = $rows->where('blank', true);
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    $seconds = $submission->started_at ? (int) $submission->started_at->diffInSeconds($submission->submitted_at) : null;
@endphp

@section('title', $submission->student->name)
@section('subtitle', $assignment->title.' · '.$assignment->classroom->name)

@section('actions')
    <x-button variant="outline" :href="route('teach.assignments.report', $assignment)" icon="fa-arrow-left">All results</x-button>
    <x-button variant="outline" type="button" onclick="window.print()" icon="fa-print">Print</x-button>
@endsection

@section('content')
<section class="grid gap-3 sm:grid-cols-4" aria-label="Summary">
    <div class="panel p-4"><p class="text-xs uppercase tracking-wider text-gray-500">Score</p><p class="mt-1 text-2xl font-extrabold text-primary-700">{{ $fmt($submission->score) }}/{{ $fmt($submission->max_score) }}</p><p class="text-xs text-gray-500">{{ $submission->percent() }}%</p></div>
    <div class="panel p-4"><p class="text-xs uppercase tracking-wider text-gray-500">Right</p><p class="mt-1 text-2xl font-extrabold text-green-700">{{ $rows->where('right', true)->count() }}</p></div>
    <div class="panel p-4"><p class="text-xs uppercase tracking-wider text-gray-500">Wrong</p><p class="mt-1 text-2xl font-extrabold text-red-700">{{ $wrong->count() }}</p><p class="text-xs text-gray-500">{{ $blank->count() }} left blank</p></div>
    <div class="panel p-4"><p class="text-xs uppercase tracking-wider text-gray-500">Time taken</p><p class="mt-1 text-2xl font-extrabold text-primary-700">{{ QuizReport::duration($seconds) }}</p><p class="text-xs text-gray-500">Submitted {{ $submission->submitted_at->format('j M, g:ia') }}{{ $submission->is_late ? ' (late)' : '' }}</p></div>
</section>

@if ($wrong->isNotEmpty() || $blank->isNotEmpty())
    <p class="mt-4 text-sm text-gray-700"><strong>Lost marks on:</strong> {{ $rows->reject(fn ($r) => $r['right'])->map(fn ($r) => 'Q'.$r['number'])->implode(', ') }}</p>
@endif
@if ($assignment->shuffle_options)
    <p class="mt-1 text-sm text-gold-800"><i class="fas fa-shuffle mr-1" aria-hidden="true"></i>Options were shuffled, so answers are shown by what they say, not by letter.</p>
@endif

<ol class="mt-4 space-y-3">
    @foreach ($rows as $r)
        <li class="panel p-4 ring-1 {{ $r['right'] ? 'ring-green-200' : 'ring-red-200' }}" data-answer-row="{{ $r['number'] }}">
            <div class="flex items-start justify-between gap-3">
                <p class="font-medium text-gray-800"><span class="text-gray-400">Q{{ $r['number'] }}.</span> {{ $r['stem'] }}</p>
                <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-bold {{ $r['right'] ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-700' }}">
                    @if ($r['right'])<i class="fas fa-check" aria-hidden="true"></i> Right @elseif ($r['blank']) Blank @else<i class="fas fa-xmark" aria-hidden="true"></i> Wrong @endif
                    · {{ $fmt($r['earned']) }}/{{ $fmt($r['marks']) }}
                </span>
            </div>
            <p class="mt-2 text-sm"><span class="text-gray-500">Answered:</span> <strong class="{{ $r['right'] ? 'text-green-800' : 'text-red-700' }}">{{ $r['blank'] ? 'Left blank' : $r['given_text'] }}</strong></p>
            @unless ($r['right'])
                <p class="text-sm"><span class="text-gray-500">Correct answer:</span> <strong class="text-green-800">{{ $r['correct_text'] ?? '—' }}</strong></p>
            @endunless
        </li>
    @endforeach
</ol>

<p class="mt-4 text-sm text-gray-500">If an answer should have been accepted, go to <a href="{{ route('teach.assignments.report', $assignment) }}#questions-heading">All results → Questions</a> and use <strong>Accept as correct</strong>; every paper is marked again.</p>
@endsection

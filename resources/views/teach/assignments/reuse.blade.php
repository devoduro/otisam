@extends('layouts.portal')

@php use App\Models\Classroom\Assignment as A; @endphp

@section('title', 'Reuse from another class')
@section('subtitle', 'Copy a quiz or assignment you already made into '.$classroom->name)

@section('actions')
    <x-button variant="outline" :href="route('teach.classes.show', $classroom)" icon="fa-arrow-left">{{ $classroom->name }}</x-button>
@endsection

@section('content')
<p class="mb-4 text-sm text-gray-600">The copy is a draft in {{ $classroom->name }} with the same questions, marks and settings. You can change it before you publish; the original and its results are not touched.</p>

@forelse ($others as $other)
    <section class="panel mb-4 p-5" aria-labelledby="class-{{ $other->id }}">
        <h2 id="class-{{ $other->id }}" class="font-bold text-gray-800">{{ $other->name }}@if ($other->isArchived()) <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">Archived</span>@endif</h2>
        @foreach ($other->assignments as $a)
            <div class="mt-3 flex items-center justify-between gap-3 rounded-xl border-[1.5px] border-[#ece9f3] p-3">
                <span class="min-w-0">
                    <span class="block truncate font-semibold text-gray-800"><i class="fas {{ $a->isQuiz() ? 'fa-list-check text-gold-600' : 'fa-file-pen text-primary-600' }} mr-1" aria-hidden="true"></i> {{ $a->title }}</span>
                    <span class="text-xs text-gray-500">{{ A::TYPES[$a->type] }}@if ($a->isQuiz()) · {{ $a->questions_count }} {{ Str::plural('question', $a->questions_count) }}@endif · {{ A::STATUSES[$a->status] }}</span>
                </span>
                <form method="POST" action="{{ route('teach.assignments.copy', $a) }}">
                    @csrf
                    <input type="hidden" name="classroom_ids[]" value="{{ $classroom->id }}">
                    <x-button variant="outline" icon="fa-clone">Copy here</x-button>
                </form>
            </div>
        @endforeach
    </section>
@empty
    <div class="panel p-6 text-center text-sm text-gray-500">
        Your other classes have no quizzes or assignments yet. <a href="{{ route('teach.assignments.create', [$classroom, 'type' => 'quiz']) }}">Make a new quiz</a> instead.
    </div>
@endforelse
@endsection

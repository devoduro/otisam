@extends('layouts.portal')

@php
    use App\Models\Classroom\Assignment as A;
    $classroom = $assignment->classroom;
    $students = $classroom->students;
    $control = 'block w-full rounded-xl border-[1.5px] border-[#e2e0ea] bg-white px-3 py-2.5 text-sm';
@endphp

@section('title', $assignment->title)
@section('subtitle', A::TYPES[$assignment->type].' · '.$classroom->name.' · '.A::STATUSES[$assignment->status])

@section('actions')
    <x-button variant="outline" :href="route('teach.classes.show', $classroom)" icon="fa-arrow-left">Class</x-button>
    <x-button variant="outline" :href="route('teach.assignments.edit', $assignment)" icon="fa-pen">Edit</x-button>
    @if ($assignment->isQuiz() && $assignment->questions->isNotEmpty())
        <x-button variant="outline" :href="route('teach.assignments.print', $assignment)" target="_blank" rel="noopener" icon="fa-print">Print</x-button>
    @endif
    @if ($assignment->isQuiz() && $assignment->isPublished())
        <x-button variant="outline" :href="route('teach.assignments.participation', $assignment)" target="_blank" rel="noopener" icon="fa-clipboard-list">Who took part</x-button>
    @endif
    @if ($assignment->status === 'draft')
        <form method="POST" action="{{ route('teach.assignments.publish', $assignment) }}">@csrf<x-button variant="accent" icon="fa-paper-plane">Publish to class</x-button></form>
    @else
        <form method="POST" action="{{ route('teach.assignments.close', $assignment) }}">@csrf<x-button variant="outline" :icon="$assignment->status === 'closed' ? 'fa-lock-open' : 'fa-lock'">{{ $assignment->status === 'closed' ? 'Re-open' : 'Close submissions' }}</x-button></form>
    @endif
@endsection

@section('content')
<div class="grid gap-6 xl:grid-cols-3">
    <div class="space-y-6 xl:col-span-2">
        {{-- Details --}}
        <section class="panel p-5">
            <dl class="grid gap-3 text-sm sm:grid-cols-3">
                <div><dt class="text-gray-500">Due</dt><dd class="font-semibold text-gray-800">{{ $assignment->due_at ? $assignment->due_at->format('D j M Y, g:ia') : 'No due date' }}</dd></div>
                @if ($assignment->isQuiz())
                    <div><dt class="text-gray-500">Time limit</dt><dd class="font-semibold text-gray-800">{{ $assignment->time_limit_minutes ? $assignment->time_limit_minutes.' min' : 'None' }}</dd></div>
                    <div><dt class="text-gray-500">Questions</dt><dd class="font-semibold text-gray-800">{{ $assignment->questions->count() }} ({{ (float) $assignment->totalMarks() }} marks)</dd></div>
                    <div><dt class="text-gray-500">Options</dt><dd class="font-semibold text-gray-800">{{ $assignment->shuffle_options ? 'Shuffled' : 'Fixed order' }} · {{ $assignment->shuffle_questions ? 'Questions shuffled' : 'Questions in order' }} · {{ $assignment->block_copy ? 'Copying off' : 'Copying allowed' }}</dd></div>
                @else
                    <div><dt class="text-gray-500">Total marks</dt><dd class="font-semibold text-gray-800">{{ $assignment->max_marks !== null ? (float) $assignment->max_marks : 'Not set' }}</dd></div>
                @endif
            </dl>
            @if ($assignment->instructions)<p class="mt-4 whitespace-pre-line border-t border-gray-100 pt-4 text-sm text-gray-700">{{ $assignment->instructions }}</p>@endif
            @if ($assignment->file_name)<p class="mt-3 text-sm"><a href="{{ route('teach.assignments.handout', $assignment) }}"><i class="fas fa-paperclip mr-1" aria-hidden="true"></i>{{ $assignment->file_name }}</a></p>@endif
        </section>

        {{-- Quiz builder --}}
        @if ($assignment->isQuiz())
            <section class="panel p-5" aria-labelledby="questions-heading">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="questions-heading" class="font-bold text-gray-800">Questions</h2>
                    @if ($locked)<span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600"><i class="fas fa-lock mr-1" aria-hidden="true"></i>Locked: students have taken it</span>@endif
                </div>
                @if ($locked)
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-gold-50 px-4 py-3 text-sm text-gray-800" role="status">
                        <p class="min-w-0 flex-1">Students have already submitted this quiz, so its questions cannot change and their marks stay fair. To add, change or remove questions, make a copy: it starts as a draft with all these questions.</p>
                        @unless ($classroom->isArchived())
                            <form method="POST" action="{{ route('teach.assignments.copy', $assignment) }}">
                                @csrf
                                <input type="hidden" name="classroom_ids[]" value="{{ $classroom->id }}">
                                <x-button variant="accent" icon="fa-clone">Make an editable copy</x-button>
                            </form>
                        @endunless
                    </div>
                @endif
                @if ($assignment->shuffle_options)
                    <p class="mt-3 text-sm text-gold-800"><i class="fas fa-shuffle mr-1" aria-hidden="true"></i>Options are shuffled for each student, so the letters below are not the letters students see. Go over answers by what the option says.</p>
                @endif

                <ol class="mt-3 space-y-3">
                    @forelse ($assignment->questions as $question)
                        @php
                            $revision = $revisions[$question->pivot->question_revision_id] ?? null;
                        @endphp
                        <li class="rounded-xl border-[1.5px] border-[#ece9f3] p-3">
                            <div class="flex items-start justify-between gap-3">
                                <p class="text-sm font-semibold text-gray-800">{{ $loop->iteration }}. {{ $revision?->stem }}</p>
                                @unless ($locked)
                                    <div class="flex shrink-0 items-center gap-3">
                                        <a href="{{ route('teach.assignments.questions.edit', [$assignment, $question]) }}" class="text-sm font-semibold text-primary-700" title="Edit question"><i class="fas fa-pen" aria-hidden="true"></i> Edit<span class="sr-only"> question {{ $loop->iteration }}</span></a>
                                        <form method="POST" action="{{ route('teach.assignments.questions.destroy', [$assignment, $question]) }}">@csrf @method('DELETE')
                                            <button type="submit" class="text-gray-400 hover:text-red-600" title="Remove question"><i class="fas fa-xmark" aria-hidden="true"></i><span class="sr-only">Remove question {{ $loop->iteration }}</span></button>
                                        </form>
                                    </div>
                                @endunless
                            </div>
                            @include('teach.assignments.partials.answer-key', ['type' => $question->type, 'payload' => $revision?->payload, 'key' => $keys[$question->pivot->question_revision_id] ?? []])
                            <p class="mt-1 text-xs text-gray-400">{{ \App\Services\Classroom\QuizAnswer::TYPES[$question->type] ?? $question->type }} · {{ (float) $question->pivot->marks == 1 ? '1 mark' : (float) $question->pivot->marks.' marks' }} · {{ $question->owner_scope === 'teacher' ? 'Your question' : 'From the question bank' }}</p>
                        </li>
                    @empty
                        <li class="text-sm text-gray-500">No questions yet. Add some from the bank or write your own below.</li>
                    @endforelse
                </ol>

                @unless ($locked)
                    <a href="{{ route('teach.assignments.bank', $assignment) }}" class="mt-5 flex items-center justify-between gap-3 rounded-xl border-[1.5px] border-primary-600 bg-white p-4 no-underline hover:bg-primary-50">
                        <span>
                            <span class="block font-semibold text-primary-800"><i class="fas fa-list-check mr-1" aria-hidden="true"></i> Choose from the question bank</span>
                            <span class="block text-sm text-gray-600">Browse by subject and topic, read each question and its answer, and tick the ones you want.</span>
                        </span>
                        <i class="fas fa-chevron-right text-primary-600" aria-hidden="true"></i>
                    </a>
                    @if ($otherQuizzes->isNotEmpty())
                        <form method="POST" action="{{ route('teach.assignments.questions.from-quiz', $assignment) }}" class="mt-4 rounded-xl border-[1.5px] border-[#ece9f3] p-4">
                            @csrf
                            <h3 class="font-semibold text-primary-800"><i class="fas fa-copy mr-1" aria-hidden="true"></i> Add questions from another of your quizzes</h3>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <select name="source_id" required class="{{ $control }} min-w-0 flex-1" aria-label="Quiz to take questions from">
                                    <option value="">Choose a quiz</option>
                                    @foreach ($otherQuizzes->groupBy(fn ($q) => $q->classroom?->name ?? 'Other') as $className => $quizzes)
                                        <optgroup label="{{ $className }}">
                                            @foreach ($quizzes as $q)<option value="{{ $q->id }}" @selected((int) old('source_id') === $q->id)>{{ $q->title }} · {{ $q->questions_count }} {{ Str::plural('question', $q->questions_count) }}</option>@endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                                <x-button variant="outline" icon="fa-plus">Add its questions</x-button>
                            </div>
                            @error('source_id')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </form>
                    @endif
                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                        <form method="POST" action="{{ route('teach.assignments.questions.bank', $assignment) }}" class="rounded-xl bg-primary-50 p-4" data-bank-form data-topics-url="{{ route('teach.assignments.bank-topics') }}">
                            @csrf
                            <h3 class="font-semibold text-primary-800"><i class="fas fa-shuffle mr-1" aria-hidden="true"></i> Add random questions from the bank</h3>
                            <div class="mt-3 space-y-3">
                                <select name="subject_id" class="{{ $control }}" required aria-label="Subject" data-bank-subject>
                                    @include('partials.subject-options', ['levels' => $levels, 'selected' => old('subject_id', $classroom->subject_id)])
                                </select>
                                <select name="topic_id" class="{{ $control }}" aria-label="Topic" data-bank-topic>
                                    <option value="">All topics</option>
                                    @foreach ($bankTopics as $t)<option value="{{ $t['id'] }}">{{ $t['title'] }}{{ $t['year'] ? ' ('.$t['year'].')' : '' }} · {{ $t['count'] }} questions</option>@endforeach
                                </select>
                                <div class="grid grid-cols-2 gap-3">
                                    <select name="count" class="{{ $control }}" aria-label="How many questions">
                                        @foreach ([5, 10, 15, 20, 25, 30, 40, 50] as $n)<option value="{{ $n }}" @selected($n === 10)>{{ $n }} questions</option>@endforeach
                                    </select>
                                    <select name="difficulty" class="{{ $control }}" aria-label="Difficulty">
                                        <option value="">Mixed difficulty</option>
                                        @foreach (['easy', 'medium', 'hard'] as $d)<option value="{{ $d }}">{{ ucfirst($d) }}</option>@endforeach
                                    </select>
                                </div>
                                <x-button full icon="fa-plus">Add random questions</x-button>
                            </div>
                        </form>

                        <form method="POST" action="{{ route('teach.assignments.questions.store', $assignment) }}" class="rounded-xl bg-gold-50 p-4" data-question-form>
                            @csrf
                            <h3 class="font-semibold text-gold-800"><i class="fas fa-pen-to-square mr-1" aria-hidden="true"></i> Write your own question</h3>
                            <div class="mt-3 space-y-2">
                                <div class="flex flex-wrap gap-1 rounded-xl bg-white p-1 text-xs font-semibold text-gray-700" role="radiogroup" aria-label="Question type">
                                    @foreach (\App\Services\Classroom\QuizAnswer::TYPES as $value => $label)
                                        <label class="cursor-pointer rounded-lg px-2.5 py-1.5 has-[:checked]:bg-gold-500 has-[:checked]:text-primary-950"><input type="radio" name="type" value="{{ $value }}" class="sr-only" @checked(old('type', 'mcq') === $value)>{{ $label }}</label>
                                    @endforeach
                                </div>
                                <select name="subject_id" class="{{ $control }}" required aria-label="Subject">
                                    @include('partials.subject-options', ['levels' => $levels, 'selected' => old('subject_id', $classroom->subject_id)])
                                </select>
                                <textarea name="stem" rows="2" maxlength="2000" required class="{{ $control }}" placeholder="Question" aria-label="Question">{{ old('stem') }}</textarea>
                                @error('stem')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                                @include('teach.assignments.partials.answer-fields', ['type' => null, 'options' => old('options', []), 'correct' => old('correct'), 'tfCorrect' => old('tf_correct'), 'accepted' => old('accepted', []), 'control' => $control, 'compact' => true])
                                <textarea name="explanation" rows="2" maxlength="2000" class="{{ $control }}" placeholder="Explanation (optional)" aria-label="Explanation">{{ old('explanation') }}</textarea>
                                <x-button full variant="accent" icon="fa-plus">Add question</x-button>
                            </div>
                        </form>
                    </div>
                @endunless
            </section>
        @endif

        {{-- Submissions --}}
        @if ($assignment->isPublished())
            <section class="panel p-5" aria-labelledby="subs-heading">
                <h2 id="subs-heading" class="font-bold text-gray-800">Submissions ({{ $submissions->filter->isSubmitted()->count() }}/{{ $students->count() }})</h2>
                <div class="mt-3 space-y-3">
                    @forelse ($students as $student)
                        @php $s = $submissions[$student->id] ?? null; @endphp
                        <details class="rounded-xl border-[1.5px] border-[#ece9f3] p-3" @if ($s?->isSubmitted() && ! $s->isGraded() && ! $assignment->isQuiz()) open @endif>
                            <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2">
                                <span class="font-semibold text-gray-800">{{ $student->name }}</span>
                                <span class="text-sm">
                                    @if (! $s?->isSubmitted())
                                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">{{ $s?->started_at ? 'Started' : 'Not handed in' }}</span>
                                    @else
                                        @if ($s->is_late)<span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Late</span>@endif
                                        @if ($assignment->isQuiz() && $s->tab_leaves)<span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700" title="Times the student switched away from the quiz page">Left page {{ $s->tab_leaves }}&times;</span>@endif
                                        @if ($s->score !== null)<span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-bold text-green-800">{{ (float) $s->score }}/{{ (float) $s->max_score }}</span>
                                        @else<span class="rounded-full bg-gold-100 px-2 py-0.5 text-xs font-semibold text-gold-800">To mark</span>@endif
                                        <span class="text-xs text-gray-500">{{ $s->submitted_at->format('j M, g:ia') }}</span>
                                    @endif
                                </span>
                            </summary>
                            @if ($s?->isSubmitted())
                                <div class="mt-3 border-t border-gray-100 pt-3 text-sm">
                                    @if ($s->body)<div class="whitespace-pre-line rounded-lg bg-gray-50 p-3 text-gray-700">{{ $s->body }}</div>@endif
                                    @if ($s->file_name)<p class="mt-2"><a href="{{ route('teach.assignments.submission-file', [$assignment, $s]) }}"><i class="fas fa-paperclip mr-1" aria-hidden="true"></i>{{ $s->file_name }}</a></p>@endif
                                    <form method="POST" action="{{ route('teach.assignments.grade', [$assignment, $s]) }}" class="mt-3 grid gap-2 sm:grid-cols-[8rem_1fr_auto] sm:items-start">
                                        @csrf @method('PUT')
                                        @unless ($assignment->isQuiz())
                                            <input type="number" name="score" step="0.5" min="0" @if ($assignment->max_marks) max="{{ (float) $assignment->max_marks }}" @endif value="{{ $s->score !== null ? (float) $s->score : '' }}" class="{{ $control }}" placeholder="Score" aria-label="Score for {{ $student->name }}">
                                        @else
                                            <a href="{{ route('teach.assignments.answers', [$assignment, $s]) }}" class="py-2 font-semibold">Auto-marked · See answers</a>
                                        @endunless
                                        <textarea name="feedback" rows="1" maxlength="3000" class="{{ $control }}" placeholder="Feedback for the student" aria-label="Feedback for {{ $student->name }}">{{ $s->feedback }}</textarea>
                                        <x-button icon="fa-check">Save</x-button>
                                    </form>
                                </div>
                            @endif
                        </details>
                    @empty
                        <p class="text-sm text-gray-500">No students in this class yet.</p>
                    @endforelse
                </div>
            </section>
        @endif
    </div>

    <aside class="space-y-4">
        {{-- Share with students: a short link that signs them in and opens this work. --}}
        @php
            $studentLink = \App\Http\Controllers\Learn\QuizLinkController::url($assignment);
            $shareText = $assignment->title.': open '.$studentLink.' and sign in with your username and PIN.'
                .($assignment->isQuiz() && $assignment->time_limit_minutes ? ' You have '.$assignment->time_limit_minutes.' minutes once you start.' : '')
                .($assignment->due_at ? ' Due '.$assignment->due_at->format('D j M, g:ia').'.' : '');
        @endphp
        <section class="panel p-5" aria-labelledby="share-heading" data-share>
            <h2 id="share-heading" class="text-sm font-bold text-gray-800"><i class="fas fa-link mr-1 text-gold-600" aria-hidden="true"></i>Share with students</h2>
            @unless ($assignment->isPublished())
                <p class="mt-1 rounded-lg bg-gold-50 px-3 py-2 text-xs text-gray-700">Publish first: until then students who open the link will not see this {{ $assignment->isQuiz() ? 'quiz' : 'assignment' }}.</p>
            @endunless
            <p class="mt-1 text-xs text-gray-500">Students open the link, sign in with their username and PIN, and go straight to this {{ $assignment->isQuiz() ? 'quiz' : 'assignment' }}.</p>
            <div class="mt-3 flex gap-2">
                <input type="text" readonly value="{{ $studentLink }}" class="{{ $control }} font-mono text-xs" aria-label="Link for students" data-share-link onclick="this.select()">
                <button type="button" class="shrink-0 rounded-xl bg-primary-600 px-3 text-sm font-bold text-white hover:bg-primary-700" data-share-copy
                        onclick="var b = this; navigator.clipboard.writeText(this.previousElementSibling.value).then(function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 2000); });">Copy</button>
            </div>
            <div class="mt-3 grid gap-2">
                <a href="https://wa.me/?text={{ rawurlencode($shareText) }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 rounded-xl border-[1.5px] border-[#e2e0ea] px-3 py-2 text-sm font-semibold text-primary-700 no-underline hover:border-gold-500"><i class="fab fa-whatsapp text-green-600" aria-hidden="true"></i>Share on WhatsApp</a>
                @unless ($classroom->isArchived())
                    <a href="{{ route('teach.classes.message', [$classroom, 'body' => $shareText]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border-[1.5px] border-[#e2e0ea] px-3 py-2 text-sm font-semibold text-primary-700 no-underline hover:border-gold-500"><i class="fas fa-paper-plane" aria-hidden="true"></i>Send to the class by SMS or email</a>
                @endunless
            </div>
        </section>

        @if ($assignment->isPublished() && $submissions->filter->isSubmitted()->isNotEmpty())
            @php
                $scored = $submissions->filter(fn ($s) => $s->isSubmitted() && $s->percent() !== null);
            @endphp
            <section class="panel p-5">
                <h2 class="text-sm font-bold text-gray-800">Class results</h2>
                <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-gray-500">Handed in</dt><dd class="text-xl font-extrabold text-primary-700">{{ $submissions->filter->isSubmitted()->count() }}/{{ $students->count() }}</dd></div>
                    <div><dt class="text-gray-500">Average</dt><dd class="text-xl font-extrabold text-primary-700">{{ $scored->isNotEmpty() ? round($scored->avg(fn ($s) => $s->percent())).'%' : '—' }}</dd></div>
                </dl>
                @if ($assignment->isQuiz())
                    <x-button class="mt-4" full variant="accent" :href="route('teach.assignments.report', $assignment)" icon="fa-chart-column">Results, answers &amp; re-marking</x-button>
                @endif
            </section>
        @endif
        <section class="panel p-5" aria-labelledby="copy-heading">
            <h2 id="copy-heading" class="text-sm font-bold text-gray-800"><i class="fas fa-clone mr-1 text-gold-600" aria-hidden="true"></i>Use in another class</h2>
            @if ($otherClasses->isEmpty())
                <p class="mt-2 text-sm text-gray-500">You have no other classes yet. <a href="{{ route('teach.classes.create') }}">Create a class</a> to give it this {{ $assignment->type }} too.</p>
            @else
                <p class="mt-1 text-xs text-gray-500">Each class gets its own draft copy with the same {{ $assignment->isQuiz() ? 'questions, marks and settings' : 'instructions and handout' }}. Results stay separate.</p>
                <form method="POST" action="{{ route('teach.assignments.copy', $assignment) }}" class="mt-3 space-y-2">
                    @csrf
                    @foreach ($otherClasses as $other)
                        <label class="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" name="classroom_ids[]" value="{{ $other->id }}" class="rounded border-gray-300" @checked(in_array($other->id, old('classroom_ids', [])))> {{ $other->name }}</label>
                    @endforeach
                    @error('classroom_ids')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                    <x-button full variant="outline" icon="fa-clone">Copy to selected classes</x-button>
                </form>
            @endif
        </section>
        <form method="POST" action="{{ route('teach.assignments.destroy', $assignment) }}" onsubmit="return confirm('Delete this {{ $assignment->type }} and all submissions?')">
            @csrf @method('DELETE')
            <button type="submit" class="text-sm font-semibold text-red-600 hover:text-red-700"><i class="fas fa-trash mr-1" aria-hidden="true"></i>Delete {{ $assignment->type }}</button>
        </form>
    </aside>
</div>
@endsection

@push('scripts')
<script>
// Reload the topic list when the teacher picks another subject.
(function () {
    var form = document.querySelector('[data-bank-form]');
    if (!form) { return; }
    var subject = form.querySelector('[data-bank-subject]'), topic = form.querySelector('[data-bank-topic]');
    subject.addEventListener('change', function () {
        topic.innerHTML = '<option value="">All topics</option>';
        if (!subject.value) { return; }
        fetch(form.dataset.topicsUrl + '?subject_id=' + encodeURIComponent(subject.value), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : []; })
            .then(function (topics) {
                topics.forEach(function (t) {
                    var o = document.createElement('option');
                    o.value = t.id;
                    o.textContent = t.title + (t.year ? ' (' + t.year + ')' : '') + ' · ' + t.count + ' questions';
                    topic.appendChild(o);
                });
            });
    });
})();
</script>
@endpush

@push('scripts')
<script>
// "Write your own question": show only the answer fields for the chosen type. Hidden fields are
// disabled so they are neither required nor sent.
document.querySelectorAll('[data-question-form]').forEach(function (form) {
    function show() {
        var checked = form.querySelector('input[name="type"]:checked'), type = checked ? checked.value : 'mcq';
        form.querySelectorAll('[data-type-panel]').forEach(function (panel) {
            var off = panel.dataset.typePanel !== type;
            panel.hidden = off;
            panel.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = off; });
        });
    }
    form.addEventListener('change', function (e) { if (e.target.name === 'type') { show(); } });
    show();
});
</script>
@endpush

{{--
    Under each question on the results page: every answer students gave, and re-marking.
    Fill-in: accept a wrong answer as correct, or stop accepting one. Multiple choice / true-false:
    make another option the correct one. Every change marks all papers again. Needs $q, $assignment.
--}}
@php
    $counts = collect($q['breakdown'])->pluck('count', 'value');
    $btn = 'rounded-lg border border-[#e2e0ea] bg-white px-2 py-0.5 text-xs font-semibold text-primary-700 hover:border-gold-500';
@endphp
<details class="mt-2 rounded-lg bg-gray-50 px-3 py-2 text-sm" data-remark="{{ $q['ulid'] }}">
    <summary class="cursor-pointer font-semibold text-primary-700">Answers given and re-marking</summary>

    @if ($q['type'] === 'fill_in')
        <ul class="mt-2 space-y-1">
            @forelse ($q['breakdown'] as $b)
                <li class="flex flex-wrap items-center gap-2">
                    <span class="font-bold {{ $b['right'] ? 'text-green-700' : 'text-red-600' }}">{{ $b['right'] ? '✓' : '✗' }}</span>
                    <span class="font-medium text-gray-800">"{{ $b['text'] }}"</span>
                    <span class="text-gray-500">× {{ $b['count'] }}</span>
                    @unless ($b['right'])
                        <form method="POST" action="{{ route('teach.assignments.remark.accept', [$assignment, $q['ulid']]) }}" onsubmit="return confirm(@js('Accept "'.$b['text'].'" as correct and mark every paper again?'))">
                            @csrf
                            <input type="hidden" name="answer" value="{{ $b['value'] }}">
                            <button type="submit" class="{{ $btn }}">Accept as correct</button>
                        </form>
                    @endunless
                </li>
            @empty
                <li class="text-gray-500">Nobody answered this question.</li>
            @endforelse
        </ul>
        <div class="mt-3 border-t border-gray-200 pt-2">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Accepted answers</p>
            <ul class="mt-1 flex flex-wrap gap-2">
                @foreach ($q['accepted'] as $answer)
                    <li class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2 py-0.5 text-green-800">
                        {{ $answer }}
                        @if (count($q['accepted']) > 1)
                            <form method="POST" action="{{ route('teach.assignments.remark.unaccept', [$assignment, $q['ulid']]) }}" onsubmit="return confirm(@js('Stop accepting "'.$answer.'" and mark every paper again?'))">
                                @csrf
                                <input type="hidden" name="answer" value="{{ $answer }}">
                                <button type="submit" class="text-green-900 hover:text-red-600" title="Stop accepting"><i class="fas fa-xmark" aria-hidden="true"></i><span class="sr-only">Stop accepting {{ $answer }}</span></button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @else
        <ul class="mt-2 space-y-1">
            @foreach ($q['options'] as $o)
                <li class="flex flex-wrap items-center gap-2">
                    <span class="font-bold {{ $o['correct'] ? 'text-green-700' : 'text-gray-400' }}">{{ $o['correct'] ? '✓' : '·' }}</span>
                    <span class="{{ $o['correct'] ? 'font-semibold text-green-800' : 'text-gray-800' }}">@if ($q['type'] === 'mcq' && ! $assignment->shuffle_options){{ $o['id'] }}. @endif{{ $o['text'] }}</span>
                    <span class="text-gray-500">chosen by {{ $counts[$o['id']] ?? 0 }}</span>
                    @if ($o['correct'])
                        <span class="text-xs text-green-700">(correct answer)</span>
                    @else
                        <form method="POST" action="{{ route('teach.assignments.remark.correct', [$assignment, $q['ulid']]) }}" onsubmit="return confirm(@js('Make "'.$o['text'].'" the correct answer and mark every paper again? Students who chose the old answer will lose this mark.'))">
                            @csrf
                            <input type="hidden" name="option" value="{{ $o['id'] }}">
                            <button type="submit" class="{{ $btn }}">Make this the correct answer</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    <p class="mt-2 text-xs text-gray-500">Changes apply to this quiz only, are recorded in the audit log, and every paper is marked again straight away.</p>
</details>

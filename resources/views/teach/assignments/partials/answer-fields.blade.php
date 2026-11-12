{{--
    The answer part of a teacher's question form. With a $type, only that type's fields; with no
    $type, all three in [data-type-panel] blocks for the page script to switch between.
    Needs $type, $options, $correct, $tfCorrect, $accepted, $control and $compact (the small form on the quiz page).
--}}
@foreach ($type ? [$type] : array_keys(\App\Services\Classroom\QuizAnswer::TYPES) as $panel)
    <div class="space-y-2" @if (! $type) data-type-panel="{{ $panel }}" @endif>
        @if ($panel === 'mcq')
            @unless ($compact)<p class="mb-1.5 text-[13.5px] font-bold text-primary-800">Options <span class="font-normal text-gray-500">(tick the correct answer)</span></p>@endunless
            @foreach (array_slice(['A', 'B', 'C', 'D', 'E'], 0, max(4, count($options))) as $i => $letter)
                <label class="flex items-center gap-2">
                    <input type="radio" name="correct" value="{{ $letter }}" required class="accent-[#28409e]" @checked($correct === $letter) title="Mark {{ $letter }} as the correct answer">
                    <span class="w-4 text-sm font-bold">{{ $letter }}</span>
                    <input name="options[]" value="{{ $options[$i] ?? '' }}" required maxlength="500" class="{{ $control }}" aria-label="Option {{ $letter }}">
                </label>
            @endforeach
            @error('options')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @error('options.*')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @error('correct')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @if ($compact)<p class="text-xs text-gray-500">Tick the circle beside the correct answer.</p>@endif
        @elseif ($panel === 'true_false')
            @unless ($compact)<p class="mb-1.5 text-[13.5px] font-bold text-primary-800">Answer</p>@endunless
            <p class="text-xs text-gray-500">Write a statement in the question box, then choose whether it is true or false.</p>
            <div class="flex gap-2">
                @foreach (['A' => 'True', 'B' => 'False'] as $value => $label)
                    <label class="flex flex-1 cursor-pointer items-center justify-center gap-2 rounded-xl border-[1.5px] border-[#e2e0ea] bg-white px-3 py-2.5 text-sm font-semibold has-[:checked]:border-primary-600 has-[:checked]:bg-primary-50">
                        <input type="radio" name="tf_correct" value="{{ $value }}" required class="accent-[#28409e]" @checked($tfCorrect === $value)> {{ $label }}
                    </label>
                @endforeach
            </div>
            @error('tf_correct')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        @else
            @unless ($compact)<p class="mb-1.5 text-[13.5px] font-bold text-primary-800">Accepted answers</p>@endunless
            <p class="text-xs text-gray-500">Show the gap in the question as ____. Type the correct answer, and any other way of writing it you will accept. Capital letters and extra spaces do not matter.</p>
            @foreach (range(0, max(2, count($accepted) - 1)) as $i)
                <input name="accepted[]" value="{{ $accepted[$i] ?? '' }}" maxlength="{{ \App\Services\Classroom\QuizAnswer::MAX_TYPED }}" @if ($i === 0) required @endif class="{{ $control }}" placeholder="{{ $i === 0 ? 'Correct answer' : 'Also accept (optional)' }}" aria-label="{{ $i === 0 ? 'Correct answer' : 'Also accept' }}">
            @endforeach
            @error('accepted')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @error('accepted.*')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        @endif
    </div>
@endforeach

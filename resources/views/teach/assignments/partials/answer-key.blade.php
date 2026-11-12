{{-- A question's answer for the teacher: the options with the right one in green, or the accepted fill-in answers. Needs $type, $payload, $key. --}}
@php $correct = $key['correct'] ?? null; @endphp
@if ($type === 'fill_in')
    <span class="mt-2 block text-sm font-semibold text-green-700">Answer: {{ implode(' / ', $key['accepted'] ?? []) ?: '—' }} <i class="fas fa-check" aria-label="correct"></i></span>
@else
    <span class="mt-2 grid gap-1 text-sm sm:grid-cols-2">
        @foreach ($payload['options'] ?? [] as $o)
            <span class="{{ $o['id'] === $correct ? 'font-semibold text-green-700' : 'text-gray-600' }}">@if ($type !== 'true_false'){{ $o['id'] }}. @endif{{ $o['text'] }}@if ($o['id'] === $correct) <i class="fas fa-check" aria-label="correct"></i>@endif</span>
        @endforeach
    </span>
@endif

@extends('layouts.portal')

@section('title', 'Message '.$classroom->name)
@section('subtitle', 'Send an SMS or email to your students, or to their parents or guardians.')

@section('actions')
    <x-button variant="outline" :href="route('teach.classes.show', $classroom)" icon="fa-arrow-left">Class</x-button>
@endsection

@section('content')
@php
    $control = 'block w-full rounded-xl border-[1.5px] border-[#e2e0ea] bg-white px-3.5 py-3 text-[15px]';
    $label = 'mb-1.5 block text-[13.5px] font-bold text-primary-800';
    $statusTone = ['sent' => 'text-green-700', 'delivered' => 'text-green-700', 'queued' => 'text-gray-500', 'failed' => 'text-red-600', 'suppressed' => 'text-gray-500'];
@endphp
<x-flash />
<div class="grid gap-6 lg:grid-cols-3">
    <form method="POST" action="{{ route('teach.classes.message.store', $classroom) }}" class="space-y-5 lg:col-span-2"
          x-data="{ channel: '{{ old('channel', 'sms') }}', who: '{{ old('who', 'all') }}', body: @js(old('body', $prefill)), ok: true,
                    get parts() { var t = this.body; if (!t) return 0; var plain = /^[\x20-\x7E\n£¥èéùìòÇØøÅåÆæßÉÄÖÑÜ§äöñüà]*$/.test(t); var single = plain ? 160 : 70, multi = plain ? 153 : 67; return t.length <= single ? 1 : Math.ceil(t.length / multi); } }"
          @submit="if (!confirm('Send this message to ' + (who === 'all' ? 'the whole class' : 'the chosen students') + '? SMS messages are paid for and cannot be recalled.')) $event.preventDefault()">
        @csrf

        <section class="panel space-y-5 p-6">
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="channel" class="{{ $label }}">Send by</label>
                    <select id="channel" name="channel" x-model="channel" class="{{ $control }}">
                        @foreach ($channels as $key => $name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('channel')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="audience" class="{{ $label }}">To</label>
                    <select id="audience" name="audience" class="{{ $control }}">
                        @foreach ($audiences as $key => $name)<option value="{{ $key }}" @selected(old('audience', 'students') === $key)>{{ $name }}</option>@endforeach
                    </select>
                    <p class="mt-1 text-xs text-gray-500">Parents and guardians are reached by SMS only, on the number on the student's profile.</p>
                    @error('audience')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            </div>

            <div x-show="channel !== 'sms'" x-cloak>
                <label for="subject" class="{{ $label }}">Email subject <span class="font-normal text-gray-500">(optional)</span></label>
                <input id="subject" name="subject" type="text" maxlength="150" value="{{ old('subject') }}" class="{{ $control }}" placeholder="{{ $classroom->name }}: message from {{ auth()->user()->name }}">
                @error('subject')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="body" class="{{ $label }}">Message</label>
                <textarea id="body" name="body" rows="5" maxlength="1000" required x-model="body" class="{{ $control }}" placeholder="e.g. Tomorrow's Computing class starts at 8:00. Bring your exercise book.">{{ old('body', $prefill) }}</textarea>
                <p class="mt-1 text-xs text-gray-500">Your name is added at the end. Plain text only.<span x-show="channel !== 'mail' && body" x-cloak> This is about <strong x-text="parts"></strong> SMS part(s) for each person<span x-show="parts > 1"> (long messages cost more)</span>.</span></p>
                @error('body')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>

            <fieldset>
                <legend class="{{ $label }}">Who in the class</legend>
                <label class="mr-4 inline-flex items-center gap-2 text-sm"><input type="radio" name="who" value="all" x-model="who"> The whole class ({{ $classroom->students->count() }})</label>
                <label class="inline-flex items-center gap-2 text-sm"><input type="radio" name="who" value="some" x-model="who"> Only students I tick</label>
                <div x-show="who === 'some'" x-cloak class="mt-3 grid max-h-64 gap-1 overflow-y-auto rounded-xl border border-gray-200 p-3 sm:grid-cols-2">
                    @foreach ($classroom->students as $s)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="students[]" value="{{ $s->id }}" @checked(in_array($s->id, old('students', [])))> {{ $s->name }}</label>
                    @endforeach
                </div>
                @error('students')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </fieldset>
        </section>

        <x-button icon="fa-paper-plane">Send message</x-button>
    </form>

    <aside class="space-y-6">
        <section class="panel p-5">
            <h2 class="text-sm font-bold text-gray-800">Who can be reached</h2>
            <ul class="mt-2 space-y-1 text-sm text-gray-600">
                <li><i class="fas fa-mobile-screen mr-1 w-4 text-center text-gray-400" aria-hidden="true"></i>{{ $reach['phones'] }} of {{ $classroom->students->count() }} students have a phone number</li>
                <li><i class="fas fa-envelope mr-1 w-4 text-center text-gray-400" aria-hidden="true"></i>{{ $reach['emails'] }} have an email address</li>
                <li><i class="fas fa-people-roof mr-1 w-4 text-center text-gray-400" aria-hidden="true"></i>{{ $reach['guardians'] }} have a parent or guardian number</li>
            </ul>
            <p class="mt-3 text-xs text-gray-500">Students can add their own numbers under <strong>My profile</strong>. Today you have sent {{ $sentToday }} of {{ $limit }} messages.</p>
        </section>

        <section class="panel p-5">
            <h2 class="text-sm font-bold text-gray-800">Recent messages</h2>
            @forelse ($history as $h)
                <div class="mt-3 border-t border-gray-100 pt-3 text-sm first:border-0 first:pt-0">
                    <p class="text-gray-800">{{ \Illuminate\Support\Str::limit($h['message']->body, 90) }}</p>
                    <p class="mt-0.5 text-xs text-gray-500">{{ $h['message']->created_at->diffForHumans() }} · {{ $channels[$h['message']->channel] }} · {{ $h['message']->recipients }} {{ \Illuminate\Support\Str::plural('recipient', $h['message']->recipients) }}@if ($h['message']->skipped), {{ $h['message']->skipped }} not reachable @endif</p>
                    <p class="mt-0.5 text-xs">@foreach ($h['delivery'] as $status => $n)<span class="mr-2 {{ $statusTone[$status] ?? 'text-gray-500' }}">{{ $n }} {{ $status }}</span>@endforeach</p>
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-500">Nothing sent to this class yet.</p>
            @endforelse
        </section>
    </aside>
</div>
@endsection

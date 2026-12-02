@php
    $classroom = $assignment->classroom;
    $total = $items->sum('marks');
    $objective = $items->whereIn('type', ['mcq', 'true_false'])->count();
    $minutes = $assignment->time_limit_minutes;
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    $answerText = function (array $item) {
        $key = $item['key'];
        $options = collect($item['revision']->payload['options'] ?? [])->pluck('text', 'id');

        return match ($item['type']) {
            'mcq' => isset($key['correct']) ? $key['correct'].'. '.($options[$key['correct']] ?? '') : '—',
            'true_false' => $options[$key['correct'] ?? ''] ?? '—',
            'fill_in' => implode(' / ', $key['accepted'] ?? []) ?: '—',
            default => $key['model'] ?? '—',
        };
    };
    $defaultInstructions = 'Answer ALL questions.'
        .($objective ? ' For each multiple-choice question, circle the letter of the correct answer'.($grid ? ' or shade it on the answer grid' : '').'.' : '')
        .($items->contains('type', 'true_false') ? ' For True/False, circle True or False.' : '')
        .($items->contains('type', 'fill_in') ? ' Write each fill-in answer on the line; spelling counts.' : '')
        .($items->contains('type', 'theory') ? ' Write theory answers in the space provided.' : '')
        .($minutes ? " Time allowed: {$minutes} minutes." : '');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $assignment->title }} · print</title>
    {{-- A plain A4 page so it prints the same on any printer. Text with a dashed outline can be edited before printing. --}}
    <style>
        @page { size: A4; margin: 14mm 13mm 16mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e9e9ee; color: #111; font-family: "Times New Roman", Times, serif; font-size: {{ ['small' => '10.5pt', 'normal' => '12pt', 'large' => '13.5pt'][$size] }}; line-height: 1.35; }
        .toolbar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; padding: 10px 16px; background: #1f2f74; color: #fff; font: 14px Arial, Helvetica, sans-serif; }
        .toolbar label { display: inline-flex; align-items: center; gap: 6px; }
        .toolbar select { padding: 4px 6px; border-radius: 6px; border: 0; font: inherit; color: #111; }
        .toolbar button, .toolbar a { padding: 7px 14px; border: 0; border-radius: 8px; font: bold 14px Arial, Helvetica, sans-serif; cursor: pointer; text-decoration: none; }
        .toolbar .print { background: #e8b53b; color: #14031f; }
        .toolbar .apply { background: #fff; color: #1f2f74; }
        .toolbar a { color: #fff; background: transparent; text-decoration: underline; }
        .toolbar .tip { flex-basis: 100%; font-size: 12.5px; opacity: .85; }
        .sheet { max-width: 210mm; margin: 16px auto; padding: 14mm 13mm 16mm; background: #fff; box-shadow: 0 2px 10px rgba(0,0,0,.12); }
        [contenteditable] { outline: 1px dashed #b9b9c6; outline-offset: 2px; }
        [contenteditable]:focus { outline: 2px solid #e8b53b; }
        header.paper { text-align: center; border-bottom: 2px solid #111; padding-bottom: 6px; margin-bottom: 8px; }
        header.paper .school { font-size: 1.35em; font-weight: bold; text-transform: uppercase; letter-spacing: .5px; }
        header.paper .title { font-size: 1.15em; font-weight: bold; margin-top: 2px; }
        header.paper .meta { margin-top: 3px; font-size: .95em; }
        .candidate { display: grid; grid-template-columns: 2.4fr 1fr 1fr; gap: 6px 14px; margin: 8px 0 6px; font-size: .95em; }
        .candidate span { display: block; border-bottom: 1px solid #111; padding-top: 14px; }
        .instructions { margin: 8px 0 12px; padding: 6px 9px; border: 1px solid #111; font-size: .95em; }
        .instructions strong { display: block; margin-bottom: 2px; }
        .questions { margin: 0; padding: 0; list-style: none; }
        .questions.two { column-count: 2; column-gap: 9mm; column-rule: 1px solid #ccc; }
        .q { break-inside: avoid; margin: 0 0 9px; display: grid; grid-template-columns: 2.1em 1fr; }
        .q .n { font-weight: bold; }
        .q .stem { margin: 0 0 3px; }
        .q .marks { float: right; margin-left: 8px; font-size: .85em; color: #444; }
        .opts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1px 14px; }
        .two .opts, .opts.long { grid-template-columns: 1fr; }
        .opts span b { display: inline-block; min-width: 1.4em; }
        .tf { letter-spacing: .5px; }
        .blank { display: inline-block; min-width: 9em; border-bottom: 1px solid #111; }
        .write-line { border-bottom: 1px solid #999; height: 1.6em; }
        .end { text-align: center; margin-top: 14px; font-weight: bold; letter-spacing: 1px; }
        .page-break { break-before: page; }
        h2.section { font-size: 1.1em; text-align: center; margin: 0 0 8px; text-transform: uppercase; letter-spacing: .5px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(42mm, 1fr)); gap: 3px 10px; font-family: Arial, Helvetica, sans-serif; font-size: 10pt; }
        .grid div { white-space: nowrap; }
        .grid b { display: inline-block; width: 2.1em; text-align: right; margin-right: 5px; }
        .bubble { display: inline-flex; align-items: center; justify-content: center; width: 1.6em; height: 1.6em; margin-right: 2px; border: 1px solid #111; border-radius: 50%; font-size: 8.5pt; }
        table.key { width: 100%; border-collapse: collapse; font-size: .95em; }
        table.key th, table.key td { border: 1px solid #999; padding: 3px 6px; text-align: left; vertical-align: top; }
        table.key th { background: #f1f1f4; }
        .keynote { font-size: .9em; color: #444; margin-bottom: 6px; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { max-width: none; margin: 0; padding: 0; box-shadow: none; }
            [contenteditable] { outline: none; }
        }
    </style>
</head>
<body>
    <form class="toolbar" method="GET">
        <label>Print
            <select name="part">
                <option value="paper" @selected($part === 'paper')>Question paper</option>
                <option value="key" @selected($part === 'key')>Answer key only</option>
                <option value="both" @selected($part === 'both')>Paper + answer key</option>
            </select>
        </label>
        <label>Layout
            <select name="columns">
                <option value="1" @selected($columns === 1)>One column</option>
                <option value="2" @selected($columns === 2)>Two columns (saves paper)</option>
            </select>
        </label>
        <label>Text
            <select name="size">
                @foreach (['small' => 'Small', 'normal' => 'Normal', 'large' => 'Large'] as $v => $l)<option value="{{ $v }}" @selected($size === $v)>{{ $l }}</option>@endforeach
            </select>
        </label>
        <label><input type="checkbox" name="grid" value="1" @checked($grid)> Answer grid page</label>
        <button type="submit" class="apply">Apply</button>
        <button type="button" class="print" onclick="window.print()">Print</button>
        <a href="{{ route('teach.assignments.show', $assignment) }}">Back to the quiz</a>
        <span class="tip">Tip: click the school name, title, date or instructions to change them before printing. {{ $items->count() }} questions, {{ $fmt($total) }} marks.</span>
    </form>

    <main class="sheet">
        @if ($part !== 'key')
            <header class="paper">
                <div class="school" contenteditable="true">{{ $school ?: 'Name of school' }}</div>
                <div class="title" contenteditable="true">{{ $assignment->title }}</div>
                <div class="meta" contenteditable="true">{{ collect([$classroom->subject?->name, $classroom->name])->filter()->implode(' · ') }}{{ $minutes ? ' · Time: '.$minutes.' minutes' : '' }} · Total: {{ $fmt($total) }} marks</div>
            </header>
            <div class="candidate">
                <label>Name<span></span></label>
                <label>Index No.<span></span></label>
                <label>Date<span contenteditable="true">{{ $assignment->due_at?->format('j F Y') }}</span></label>
            </div>
            <div class="instructions"><strong>Instructions</strong><span contenteditable="true">{{ $defaultInstructions }}</span></div>

            <ol class="questions {{ $columns === 2 ? 'two' : '' }}">
                @foreach ($items as $item)
                    @php
                        $rev = $item['revision'];
                        $options = $rev->payload['options'] ?? [];
                        $long = collect($options)->contains(fn ($o) => mb_strlen($o['text']) > 38);
                    @endphp
                    <li class="q">
                        <span class="n">{{ $item['number'] }}.</span>
                        <div>
                            @if ($item['type'] === 'theory')<span class="marks">[{{ $fmt($item['marks']) }} marks]</span>@endif
                            @if ($item['type'] === 'fill_in')
                                <p class="stem">{!! preg_match('/_{3,}/', $rev->stem) ? preg_replace('/_{3,}/', '<span class="blank">&nbsp;</span>', e($rev->stem)) : e($rev->stem).' <span class="blank">&nbsp;</span>' !!}</p>
                            @else
                                <p class="stem">{{ $rev->stem }}</p>
                            @endif
                            @if ($item['type'] === 'mcq')
                                <div class="opts {{ $long ? 'long' : '' }}">
                                    @foreach ($options as $o)<span><b>{{ $o['id'] }}.</b> {{ $o['text'] }}</span>@endforeach
                                </div>
                            @elseif ($item['type'] === 'true_false')
                                <div class="tf">{{ collect($options)->pluck('text')->implode('  /  ') ?: 'True  /  False' }}</div>
                            @elseif ($item['type'] === 'theory')
                                @for ($l = 0; $l < max(4, (int) $item['marks'] * 2); $l++)<div class="write-line"></div>@endfor
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
            <p class="end">END OF PAPER</p>

            @if ($grid)
                <section class="page-break">
                    <header class="paper"><div class="title">{{ $assignment->title }}: answer grid</div></header>
                    <div class="candidate"><label>Name<span></span></label><label>Index No.<span></span></label><label>Score<span></span></label></div>
                    <p class="keynote">Shade the letter of your answer. For fill-in questions, write your answer on the question paper.</p>
                    <div class="grid">
                        @foreach ($items as $item)
                            <div><b>{{ $item['number'] }}</b>
                                @if (in_array($item['type'], ['mcq', 'true_false'], true))
                                    @foreach ($item['revision']->payload['options'] ?? [] as $o)<span class="bubble">{{ $item['type'] === 'true_false' ? mb_substr($o['text'], 0, 1) : $o['id'] }}</span>@endforeach
                                @else
                                    <span style="font-size:8.5pt;color:#555">on paper</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endif

        @if ($part !== 'paper')
            <section class="{{ $part === 'both' ? 'page-break' : '' }}">
                <h2 class="section">Marking key: {{ $assignment->title }}</h2>
                <p class="keynote">For the teacher. {{ $classroom->name }} · {{ $items->count() }} questions · {{ $fmt($total) }} marks. Option letters are as printed on the question paper.</p>
                <table class="key">
                    <thead><tr><th style="width:3em">No.</th><th>Answer</th><th style="width:4.5em">Marks</th></tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr>
                                <td>{{ $item['number'] }}</td>
                                <td>{{ $answerText($item) }}
                                    @if ($item['type'] === 'theory' && ! empty($item['key']['points']))
                                        <ul style="margin:3px 0 0 1.1em;padding:0">@foreach ($item['key']['points'] as $point)<li>{{ $point }}</li>@endforeach</ul>
                                    @endif
                                </td>
                                <td>{{ $fmt($item['marks']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif
    </main>
</body>
</html>

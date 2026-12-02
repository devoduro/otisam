@php
    use App\Services\Classroom\QuizReport;
    $classroom = $assignment->classroom;
    $total = $took->count() + $missed->count();
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $assignment->title }} · who took part</title>
    {{-- A plain A4 page that prints the same on any printer. --}}
    <style>
        @page { size: A4; margin: 14mm 13mm 16mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e9e9ee; color: #111; font: 11pt Arial, Helvetica, sans-serif; line-height: 1.35; }
        .toolbar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; padding: 10px 16px; background: #1f2f74; color: #fff; font-size: 14px; }
        .toolbar label { display: inline-flex; align-items: center; gap: 6px; }
        .toolbar select { padding: 4px 6px; border-radius: 6px; border: 0; font: inherit; color: #111; }
        .toolbar button, .toolbar a { padding: 7px 14px; border: 0; border-radius: 8px; font: bold 14px Arial, Helvetica, sans-serif; cursor: pointer; }
        .toolbar .print { background: #e8b53b; color: #14031f; }
        .toolbar .apply { background: #fff; color: #1f2f74; }
        .toolbar a { color: #fff; background: transparent; text-decoration: underline; }
        .sheet { max-width: 210mm; margin: 16px auto; padding: 14mm 13mm 16mm; background: #fff; box-shadow: 0 2px 10px rgba(0,0,0,.12); }
        header { text-align: center; border-bottom: 2px solid #111; padding-bottom: 6px; margin-bottom: 10px; }
        header .school { font-size: 1.25em; font-weight: bold; text-transform: uppercase; }
        header .title { font-size: 1.1em; font-weight: bold; margin-top: 2px; }
        header .meta { margin-top: 3px; font-size: .92em; }
        .summary { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: 0 0 12px; font-size: .95em; }
        .summary b { font-size: 1.1em; }
        h2 { font-size: 1.05em; margin: 14px 0 6px; padding: 4px 8px; background: #f1f1f4; border-left: 4px solid #1f2f74; }
        h2.missed { border-left-color: #c0392b; }
        table { width: 100%; border-collapse: collapse; font-size: .92em; }
        th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #f7f7f9; }
        td.n { width: 2.6em; text-align: right; color: #555; }
        tr { break-inside: avoid; }
        .mono { font-family: "Courier New", monospace; }
        .none { padding: 8px; color: #555; font-style: italic; }
        .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 26px; font-size: .92em; }
        .sign span { display: block; border-top: 1px solid #111; padding-top: 3px; }
        .page-break { break-before: page; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { max-width: none; margin: 0; padding: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <form class="toolbar" method="GET">
        <label>Show
            <select name="show">
                <option value="both" @selected($show === 'both')>Both lists</option>
                <option value="took" @selected($show === 'took')>Took part only</option>
                <option value="missed" @selected($show === 'missed')>Did not take part only</option>
            </select>
        </label>
        <label>Order (took part)
            <select name="order">
                <option value="name" @selected($order === 'name')>By name</option>
                <option value="score" @selected($order === 'score')>By score, highest first</option>
            </select>
        </label>
        <label><input type="checkbox" name="phones" value="1" @checked($phones)> Phone numbers</label>
        <button type="submit" class="apply">Apply</button>
        <button type="button" class="print" onclick="window.print()">Print</button>
        <a href="{{ route('teach.assignments.show', $assignment) }}">Back to the quiz</a>
    </form>

    <main class="sheet">
        <header>
            @if ($school)<div class="school">{{ $school }}</div>@endif
            <div class="title">{{ $assignment->title }}</div>
            <div class="meta">{{ collect([$classroom->subject?->name, 'Class '.$classroom->name])->filter()->implode(' · ') }} · Printed {{ now()->format('j M Y, g:ia') }}</div>
        </header>

        <div class="summary">
            <span>Students in class: <b>{{ $total }}</b></span>
            <span>Took part: <b>{{ $took->count() }}</b></span>
            <span>Did not take part: <b>{{ $missed->count() }}</b></span>
            @if ($missed->where('status', 'Started, not submitted')->isNotEmpty())<span>(of these, {{ $missed->where('status', 'Started, not submitted')->count() }} started but did not submit)</span>@endif
        </div>

        @if ($show !== 'missed')
            <h2>Took part ({{ $took->count() }})</h2>
            @if ($took->isEmpty())
                <p class="none">No student has submitted this quiz yet.</p>
            @else
                <table>
                    <thead><tr><th>#</th><th>Name</th><th>Username</th><th>Score</th><th>%</th><th>Time</th><th>Submitted</th>@if ($phones)<th>Phone</th>@endif</tr></thead>
                    <tbody>
                        @foreach ($took as $i => $r)
                            <tr>
                                <td class="n">{{ $i + 1 }}</td>
                                <td>{{ $r['name'] }}</td>
                                <td class="mono">{{ $r['username'] ?? '—' }}</td>
                                <td>{{ $fmt($r['score']) }}/{{ $fmt($r['max']) }}</td>
                                <td>{{ $r['percent'] }}%</td>
                                <td>{{ QuizReport::duration($r['seconds']) }}</td>
                                <td>{{ $r['submitted_at']?->format('j M, g:ia') }}{{ $r['late'] ? ' (late)' : '' }}</td>
                                @if ($phones)<td class="mono">{{ $r['phone'] ?? '—' }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif

        @if ($show !== 'took')
            <h2 class="missed {{ $show === 'both' && $took->count() > 25 ? 'page-break' : '' }}">Did not take part ({{ $missed->count() }})</h2>
            @if ($missed->isEmpty())
                <p class="none">Every student in the class took part.</p>
            @else
                <table>
                    <thead><tr><th>#</th><th>Name</th><th>Username</th><th>Status</th>@if ($phones)<th>Phone</th><th>Parent/guardian</th>@endif<th style="width:30%">Reason / remarks</th></tr></thead>
                    <tbody>
                        @foreach ($missed as $i => $r)
                            <tr>
                                <td class="n">{{ $i + 1 }}</td>
                                <td>{{ $r['name'] }}</td>
                                <td class="mono">{{ $r['username'] ?? '—' }}</td>
                                <td>{{ $r['status'] }}</td>
                                @if ($phones)<td class="mono">{{ $r['phone'] ?? '—' }}</td><td class="mono">{{ $r['guardian_phone'] ?? '—' }}</td>@endif
                                <td></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif

        <div class="sign"><span>Teacher: {{ $assignment->teacher?->name }}</span><span>Signature / date</span></div>
    </main>
</body>
</html>

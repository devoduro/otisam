<?php

namespace App\Http\Controllers\Teach;

use App\Http\Controllers\Controller;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\LessonSession;
use App\Rules\PlainText;
use App\Services\Classroom\LessonScheduler;
use App\Services\Meetings\MeetingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** A teacher's live lessons: schedule one (Zoom, Google Meet or a pasted link) and cancel it. */
class LessonSessionController extends Controller
{
    public function __construct(private readonly LessonScheduler $scheduler) {}

    public function index(Request $request): View
    {
        $classes = Classroom::where('teacher_id', $request->user()->id)->whereNull('archived_at')->orderBy('name')->get(['id', 'ulid', 'name']);
        $mine = LessonSession::where('teacher_id', $request->user()->id)->with('classroom:id,ulid,name');

        return view('teach.lessons.index', [
            'classes' => $classes,
            'upcoming' => (clone $mine)->scheduled()->where('starts_at', '>', now()->subHours(4))->orderBy('starts_at')->get()->filter(fn ($s) => ! $s->hasEnded() || $s->starts_at->isToday())->values(),
            'past' => (clone $mine)->where(fn ($q) => $q->where('status', 'cancelled')->orWhere('starts_at', '<=', now()->subHours(4)))->latest('starts_at')->limit(15)->get(),
            'available' => $this->scheduler->available(),
            'providers' => LessonSession::PROVIDERS,
            'preselected' => $request->query('class'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'class' => ['required', 'string', 'size:26'],
            'title' => ['required', 'string', 'min:4', 'max:150', new PlainText],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:10', 'max:240'],
            'provider' => ['required', Rule::in(array_keys(LessonSession::PROVIDERS))],
            'join_url' => ['nullable', 'required_if:provider,link', 'url:https', 'max:500'],
            'description' => ['nullable', 'string', 'max:1000', new PlainText],
            'notify' => ['nullable', 'boolean'],
        ], ['join_url.required_if' => 'Paste the meeting link.', 'join_url.url' => 'The link must start with https://.'], ['duration_minutes' => 'length']);

        $classroom = Classroom::where('teacher_id', $request->user()->id)->where('ulid', $data['class'])->whereNull('archived_at')->firstOrFail();
        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['time']);
        if ($start->lt(now()->subMinutes(5))) {
            throw ValidationException::withMessages(['date' => 'Choose a time that has not passed.']);
        }

        try {
            $session = $this->scheduler->schedule($classroom, $request->user(), [
                'title' => $data['title'], 'starts_at' => $start, 'duration_minutes' => (int) $data['duration_minutes'],
                'provider' => $data['provider'], 'join_url' => $data['join_url'] ?? null, 'description' => $data['description'] ?? null,
            ], $request->boolean('notify', true));
        } catch (MeetingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('teach.lessons.index')->with('success', "Lesson scheduled for {$classroom->name} on ".$session->starts_at->format('D j M, g:ia').'.'.($request->boolean('notify', true) ? ' Students have been told.' : ''));
    }

    public function cancel(Request $request, LessonSession $session): RedirectResponse
    {
        abort_unless($session->teacher_id === $request->user()->id && ! $session->isCancelled(), 404);
        $warning = $this->scheduler->cancel($session, $request->boolean('notify', true));

        return back()->with($warning ? 'warning' : 'success', $warning ?? 'Lesson cancelled. Students have been told.');
    }
}
